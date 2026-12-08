<?php

declare(strict_types=1);

namespace App\Service;

use App\Dto\Agent\ToolContext;
use App\Infrastructure\AI\AgentToolClientInterface;
use App\Infrastructure\Approval\ApprovalGatewayInterface;
use App\Infrastructure\Approval\TelegramApprovalGateway;
use Psr\Log\LoggerInterface;

/**
 * Headless CLI runner for cron jobs:
 * - enforces non-blocking process file lock (flock) so overlapping cron runs never collide,
 * - delegates Write/Destructive approvals to ApprovalGatewayInterface (e.g. Telegram long-polling),
 * - records all actions in the shared encrypted AgentAuditRepository (visible in /agents UI).
 */
final readonly class AgentCliRunner
{
    public const EXIT_OK = 0;
    public const EXIT_ERROR = 1;
    public const EXIT_LOCKED = 2;

    public function __construct(
        private AgentRunner $agentRunner,
        private ApprovalGatewayInterface $approvalGateway,
        private string $lockFilePath,
        private int $approvalTimeoutSeconds = TelegramApprovalGateway::DEFAULT_TIMEOUT_SECONDS,
        private int $maxApprovalsPerRun = 4,
        private ?LoggerInterface $logger = null,
    ) {
    }

    /**
     * @return array{
     *     status: string,
     *     exit_code: int,
     *     text: string,
     *     tools: list<array{name: string, status: string}>,
     *     usage: array<string, int>|null
     * }
     */
    public function runWithLock(
        AgentToolClientInterface $client,
        string $prompt,
        string $model,
        int $userId,
    ): array {
        $dir = dirname($this->lockFilePath);
        if (!is_dir($dir)) {
            mkdir($dir, 0775, true);
        }

        $handle = @fopen($this->lockFilePath, 'c+');
        if ($handle === false) {
            $this->logger?->error('Agent CLI lock file cannot be opened.', ['path' => $this->lockFilePath]);
            return [
                'status' => 'error',
                'exit_code' => self::EXIT_ERROR,
                'text' => 'Nie udało się otworzyć pliku blokady procesu CLI.',
                'tools' => [],
                'usage' => null,
            ];
        }

        if (!flock($handle, LOCK_EX | LOCK_NB)) {
            fclose($handle);
            $this->logger?->warning('Agent CLI run skipped because another instance holds the lock.');
            return [
                'status' => 'locked',
                'exit_code' => self::EXIT_LOCKED,
                'text' => 'Inne wywołanie bin/agent-run.php jest już w toku (aktywna blokada flock).',
                'tools' => [],
                'usage' => null,
            ];
        }

        try {
            $context = new ToolContext(userId: $userId, chatId: 0, mode: 'cli');
            $reply = $this->agentRunner->run(
                $client,
                [['role' => 'user', 'content' => $prompt]],
                $model,
                $context,
            );

            $approvalSteps = 0;
            while ($reply->pendingApproval !== null && $approvalSteps < $this->maxApprovalsPerRun) {
                $approvalSteps++;
                $pending = $reply->pendingApproval;
                $approvalId = (int) ($pending['id'] ?? 0);
                $toolName = (string) ($pending['tool_name'] ?? '');
                $risk = (string) ($pending['risk'] ?? 'write');
                $arguments = is_array($pending['arguments'] ?? null) ? $pending['arguments'] : [];

                $decision = $this->approvalGateway->requestDecision(
                    approvalId: $approvalId,
                    toolName: $toolName,
                    risk: $risk,
                    arguments: $arguments,
                    timeoutSeconds: $this->approvalTimeoutSeconds,
                );

                $reply = $this->agentRunner->resumeAfterDecision($approvalId, $decision, $client, $context);
            }

            return [
                'status' => 'ok',
                'exit_code' => self::EXIT_OK,
                'text' => $reply->text,
                'tools' => $reply->tools,
                'usage' => $reply->usage,
            ];
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }
}
