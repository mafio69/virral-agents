<?php

declare(strict_types=1);

namespace App\Service;

use App\Dto\Agent\ToolContext;
use App\Dto\Agent\ToolResult;
use App\Dto\Agent\ToolRisk;
use App\Dto\AI\AiReply;
use App\Infrastructure\AI\AgentToolClientInterface;
use App\Infrastructure\Tools\ToolRegistry;
use App\Repository\ChatUsageRepository;
use Psr\Log\LoggerInterface;

/**
 * Runs a bounded read-only agent tool loop with daily token budget enforcement.
 * Mutating and ExternalRead tools are never executed automatically here.
 */
final readonly class AgentRunner
{
    public const DEFAULT_MAX_ITERATIONS = 6;
    public const DEFAULT_DAILY_TOKEN_BUDGET = 150000;

    public function __construct(
        private ToolRegistry $registry,
        private int $maxIterations = self::DEFAULT_MAX_ITERATIONS,
        private int $dailyTokenBudget = self::DEFAULT_DAILY_TOKEN_BUDGET,
        private ?ChatUsageRepository $usageRepository = null,
        private ?LoggerInterface $logger = null,
    ) {
    }

    public function hasReadTools(): bool
    {
        return !$this->registry->onlyRisk(ToolRisk::Read)->isEmpty();
    }

    /**
     * Executes up to maxIterations model turns using Read-only tools and returns the final AiReply.
     *
     * @param list<array<string, mixed>> $messages
     */
    public function runReadLoop(
        AgentToolClientInterface $client,
        array $messages,
        string $model,
        ToolContext $context,
    ): AiReply {
        $readTools = $this->registry->onlyRisk(ToolRisk::Read);
        $workingMessages = $messages;
        $usedToday = $this->usageRepository?->sumTokensToday() ?? 0;
        $runTokens = 0;
        $promptTotal = 0;
        $completionTotal = 0;
        $hasReportedUsage = false;
        $tainted = false;
        $toolEvents = [];

        $limit = max(1, $this->maxIterations);
        for ($iteration = 0; $iteration < $limit; $iteration++) {
            if ($this->dailyTokenBudget > 0 && ($usedToday + $runTokens) >= $this->dailyTokenBudget) {
                $this->logger?->warning('Agent daily token budget reached', [
                    'used_today' => $usedToday,
                    'run_tokens' => $runTokens,
                    'budget' => $this->dailyTokenBudget,
                ]);
                return new AiReply(
                    'Osiągnięto dzienny limit budżetu tokenów agenta. Spróbuj ponownie jutro lub zwiększ limit w konfiguracji.',
                    usage: $hasReportedUsage ? ['prompt_tokens' => $promptTotal, 'completion_tokens' => $completionTotal] : null,
                    tools: $toolEvents,
                );
            }

            $activeTools = $readTools->forContext($tainted);
            $stepReply = $client->generateWithToolCalls($workingMessages, $activeTools, $model);

            if ($stepReply->usage !== null) {
                $in = (int) ($stepReply->usage['prompt_tokens'] ?? $stepReply->usage['input_tokens'] ?? 0);
                $out = (int) ($stepReply->usage['completion_tokens'] ?? $stepReply->usage['output_tokens'] ?? 0);
                $promptTotal += $in;
                $completionTotal += $out;
                $runTokens += ($in + $out);
                $hasReportedUsage = true;
            } else {
                // Conservative character-based fallback when a provider omits usage metrics.
                $runTokens += self::estimateTokens($workingMessages, $stepReply->text);
            }

            if ($stepReply->toolCall === null) {
                return new AiReply(
                    $stepReply->text,
                    $stepReply->images,
                    usage: $hasReportedUsage ? ['prompt_tokens' => $promptTotal, 'completion_tokens' => $completionTotal] : null,
                    tools: $toolEvents,
                );
            }

            $call = $stepReply->toolCall;
            if (!$activeTools->has($call->name)) {
                return new AiReply(
                    'Przerwano wykonanie: model zażądał niedostępnego narzędzia.',
                    usage: $hasReportedUsage ? ['prompt_tokens' => $promptTotal, 'completion_tokens' => $completionTotal] : null,
                    tools: $toolEvents,
                );
            }

            $tool = $activeTools->get($call->name);
            if ($tool->risk()->requiresApprovalByDefault()) {
                return new AiReply(
                    'To narzędzie wymaga jawnej zgody użytkownika i nie może zostać wykonane automatycznie.',
                    usage: $hasReportedUsage ? ['prompt_tokens' => $promptTotal, 'completion_tokens' => $completionTotal] : null,
                    tools: $toolEvents,
                );
            }

            $rawResult = $tool->execute($call->arguments, $context);
            $isUntrusted = $rawResult->isUntrusted || $tool->producesUntrustedData();
            $result = new ToolResult(
                callId: $call->callId,
                name: $tool->name(),
                output: $rawResult->output,
                isUntrusted: $isUntrusted,
                status: $rawResult->status,
            );
            if ($isUntrusted) {
                $tainted = true;
            }

            $toolEvents[] = ['name' => $tool->name(), 'status' => $result->status];
            $this->logger?->info('Agent tool executed', [
                'tool' => $tool->name(),
                'status' => $result->status,
                'iteration' => $iteration + 1,
                'mode' => $context->mode,
            ]);

            $workingMessages[] = ['role' => 'assistant_tool_call', 'call' => $call];
            $workingMessages[] = ['role' => 'tool_result', 'result' => $result];
        }

        $this->logger?->warning('Agent max iterations reached', ['max_iterations' => $limit]);

        return new AiReply(
            'Agent osiągnął maksymalną liczbę iteracji narzędzi bez wygenerowania końcowej odpowiedzi.',
            usage: $hasReportedUsage ? ['prompt_tokens' => $promptTotal, 'completion_tokens' => $completionTotal] : null,
            tools: $toolEvents,
        );
    }

    /** @param list<array<string, mixed>> $messages */
    private static function estimateTokens(array $messages, string $replyText): int
    {
        $chars = strlen($replyText);
        foreach ($messages as $message) {
            if (is_string($message['content'] ?? null)) {
                $chars += strlen($message['content']);
            }
        }

        return max(1, (int) ceil($chars / 4));
    }
}
