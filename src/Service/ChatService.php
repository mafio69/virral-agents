<?php

declare(strict_types=1);

namespace App\Service;

use App\Dto\AI\AiReply;
use App\Dto\Chat\AddChatMessageInput;
use App\Dto\Chat\ChatResult;
use App\Dto\Chat\CreateChatInput;
use App\Exception\NotFoundException;
use App\Exception\ValidationException;
use App\Infrastructure\AI\AiClientInterface;
use App\Infrastructure\AI\OvhAiClient;
use App\Infrastructure\AI\ChatModelRegistryInterface;
use App\Exception\AiConnectionException;
use App\Repository\ChatRepository;
use Psr\Log\LoggerInterface;

final readonly class ChatService
{
    public function __construct(
        private readonly ChatRepository $chatRepository,
        private readonly OvhAiClient $ovhAiClient,
        private readonly LoggerInterface $logger,
        private readonly ChatModelRegistryInterface $modelRegistry,
        private readonly ChatReplyGeneratorInterface $replyGenerator,
        private readonly ChatImageValidator $imageValidator,
        private readonly ModelCatalogInterface $modelCatalog,
        private readonly ResearchServiceInterface $research,
        private readonly ResearchReplyGeneratorInterface $researchReply,
        private readonly HistoryCompactor $historyCompactor = new HistoryCompactor(),
        private readonly ?\App\Observability\LangfuseTrace $langfuse = null,
        private readonly ?\App\Repository\ChatUsageRepository $chatUsageRepository = null,
        private readonly ?AgentRunner $agentRunner = null,
        private readonly ?\App\Repository\AgentApprovalRepository $agentApprovalRepository = null,
        private readonly ?\App\Repository\AgentAuditRepository $agentAuditRepository = null,
        private readonly array $agentAllowedProviders = ['anthropic', 'google', 'openai'],
        private readonly ?\App\Repository\AgentMemoryRepository $agentMemoryRepository = null,
        private readonly ?\App\Repository\AgentBudgetRepository $agentBudgetRepository = null,
    ) {
    }

    public function createChat(CreateChatInput $input): ChatResult
    {
        $model = $this->resolveModel($input->model);
        if ($input->mode === 'agent') {
            $this->assertAgentProviderAllowed($model);
        }
        if ($this->usesRegistry($model)) {
            $this->modelRegistry->resolve($model);
        }
        $id = $this->chatRepository->create($input->userId, $input->title, $model, $input->mode);
        $this->research->adoptDraft($input->userId, $id);

        $this->logger->info('Chat created', ['chat_id' => $id, 'user_id' => $input->userId, 'mode' => $input->mode]);

        return new ChatResult(
            id: $id,
            userId: $input->userId,
            title: $input->title,
            createdAt: date('Y-m-d H:i:s'),
            model: $model,
            mode: $input->mode,
        );
    }

    public function getUserChats(int $userId, ?string $mode = null): array
    {
        $rows = $this->chatRepository->findByUserId($userId, $mode);

        return array_map(
            fn (array $row) => new ChatResult(
                id: (int)$row['id'],
                userId: (int)$row['user_id'],
                title: $row['title'],
                createdAt: $row['created_at'],
                model: $this->resolveModel($row['model'] ?? null),
                mode: (string)($row['mode'] ?? 'chat'),
            ),
            $rows
        );
    }

    public function getChatWithMessages(int $chatId, int $userId): ChatResult
    {
        $chat = $this->chatRepository->findById($chatId);

        if (!$chat) {
            throw new NotFoundException('Chat not found');
        }

        if ((int)$chat['user_id'] !== $userId) {
            throw new NotFoundException('Chat not found');
        }

        $messages = $this->attachUsageToMessages(
            $this->chatRepository->findMessagesByChatId($chatId)
        );
        $chatMode = (string)($chat['mode'] ?? 'chat');
        $pendingApproval = null;
        if ($chatMode === 'agent' && $this->agentApprovalRepository !== null) {
            $pending = $this->agentApprovalRepository->findPendingForChat($chatId, $userId);
            if ($pending !== null) {
                $pendingApproval = [
                    'id' => $pending['id'],
                    'tool_name' => $pending['tool_name'],
                    'risk' => $pending['risk'],
                    'arguments' => AgentSecretRedactor::redact($pending['arguments']),
                    'status' => $pending['status'],
                ];
            }
        }

        return new ChatResult(
            id: (int)$chat['id'],
            userId: (int)$chat['user_id'],
            title: $chat['title'],
            createdAt: $chat['created_at'],
            messages: $messages,
            model: $this->resolveModel($chat['model'] ?? null),
            pendingApproval: $pendingApproval,
            mode: $chatMode,
        );
    }

    public function addMessage(AddChatMessageInput $input, ?int $retryMessageId = null): array
    {
        $chat = $this->chatRepository->findById($input->chatId);

        if (!$chat) {
            throw new NotFoundException('Chat not found');
        }

        if ((int)$chat['user_id'] !== $input->userId) {
            throw new NotFoundException('Chat not found');
        }

        $history = $this->chatRepository->findMessagesByChatId($input->chatId);
        $retrySource = null;
        if ($retryMessageId !== null) {
            foreach ($history as $index => $message) {
                if ((int)$message['id'] !== $retryMessageId || $message['role'] !== 'user') {
                    continue;
                }
                // A repeated retry whose response was lost returns the existing pair.
                if (isset($history[$index + 1]) && $history[$index + 1]['role'] === 'assistant') {
                    return [$message, $history[$index + 1]];
                }
                if ($index !== count($history) - 1) {
                    throw new ValidationException('Można ponowić wyłącznie ostatnią wiadomość bez odpowiedzi.');
                }
                $retrySource = $message;
            }
            if ($retrySource === null) {
                throw new NotFoundException('Message not found');
            }
            // Retry never reuses a search consent. Existing research evidence is retained.
            $input = new AddChatMessageInput($input->chatId, $input->userId, $retrySource['content'], $retrySource['images'] ?? []);
        }
        [$selector, $client, $apiModel] = $this->resolveClient($chat);
        $images = $this->imageValidator->validate($input->images);
        if ($images !== [] && !$this->modelCatalog->supportsImages($selector)) {
            throw new ValidationException('Wybrany model nie obsługuje obrazów. Rozpocznij rozmowę z modelem tekst i obrazy.');
        }
        if ($input->research) {
            $this->research->evidence($input->userId, $input->chatId);
        }

        if ($retrySource !== null) {
            $research = $this->chatRepository->claimRetry($retryMessageId);
            $input = new AddChatMessageInput($input->chatId, $input->userId, $input->content, $images, research: $research);
            array_pop($history);
        }
        $messageHistory = $this->historyForModel($history);

        // Add user message to history for AI
        $messageHistory[] = [
            'role' => 'user',
            'content' => $this->modelContent($input->content, $images),
        ];

        $userMessageId = $retryMessageId ?? $this->chatRepository->addMessage(
            $input->chatId,
            'user',
            $input->content,
            $images,
            $input->kind,
        );

        $userMessage = [
            'id' => $userMessageId,
            'chat_id' => $input->chatId,
            'role' => 'user',
            'content' => $input->content,
            'kind' => $input->kind,
            'created_at' => $retrySource['created_at'] ?? date('Y-m-d H:i:s'),
        ];

        if ($images !== []) {
            $userMessage['images'] = $images;
        }

        if ($retryMessageId === null) {
            $this->chatRepository->startReply($userMessageId, $input->research);
        }
        $replyCompleted = false;
        register_shutdown_function(function () use (&$replyCompleted, $userMessageId): void {
            if ($replyCompleted) {
                return;
            }
            try {
                $this->chatRepository->finishReply($userMessageId, false);
            } catch (\Throwable) {
                // Best-effort unlock if the worker exits abnormally (OOM / fatal error).
            }
        });
        $startNs = (int) hrtime(true);
        // Add assistant message
        try {
            $isAgentChat = (($chat['mode'] ?? 'chat') === 'agent');
            if ($isAgentChat) {
                $this->assertAgentProviderAllowed($selector);
            }
            $useResearchReply = $input->research;
            if ($isAgentChat && $input->research) {
                $evidence = $this->research->evidence($input->userId, $input->chatId);
                $useResearchReply = $evidence['sources'] !== [] || $evidence['decisions'] !== [];
            }
            if ($useResearchReply) {
                $reply = $this->researchReply instanceof ResearchReplyGenerator
                    ? $this->researchReply->generate($client, $messageHistory, $apiModel, $input->userId, $input->chatId, $isAgentChat)
                    : $this->researchReply->generate($client, $messageHistory, $apiModel, $input->userId, $input->chatId);
            } elseif ($this->replyGenerator instanceof ChatReplyGenerator) {
                $toolContext = new \App\Dto\Agent\ToolContext(userId: $input->userId, chatId: $input->chatId);
                $reply = $this->replyGenerator->generate(
                    $client,
                    $messageHistory,
                    $apiModel,
                    $input->search,
                    $toolContext,
                    $isAgentChat,
                    $isAgentChat && $input->research,
                );
                if ($reply->webRequest !== null) {
                    $state = $this->research->propose($input->userId, $input->chatId, $reply->webRequest, 'ai');
                    $pending = array_filter($state['actions'], static fn (array $action): bool => $action['status'] === 'pending');
                    $reply = new \App\Dto\AI\AiReply(
                        $pending !== [] ? 'AI prosi o zgodę na operację WWW — panel źródeł.' : 'AI powtórzyło odrzuconą operację WWW; nie wykonano jej.',
                        search: ['status' => 'approval_required'],
                        kind: 'approval_request',
                        usage: $reply->usage,
                        traceExtra: $reply->traceExtra,
                        tools: $reply->tools,
                        tainted: $reply->tainted,
                    );
                }
            } else {
                $reply = $this->replyGenerator->generate($client, $messageHistory, $apiModel, $input->search);
            }
            $aiMessageId = $this->chatRepository->addMessage($input->chatId, 'assistant', $reply->text, $reply->images, $reply->kind);
            $this->recordUsage($aiMessageId, $apiModel, $reply);
            $this->chatRepository->finishReply($userMessageId, true);
            $replyCompleted = true;
        } catch (\Throwable $e) {
            $this->chatRepository->finishReply($userMessageId, false);
            $replyCompleted = true;
            $this->logReplyFailure('AI call failed', $e, $input->chatId, $input->userId, $selector);
            throw $e;
        }
        $endNs = (int) hrtime(true);

        $turnNumber = count(array_filter($history, static fn (array $m): bool => ($m['role'] ?? '') === 'user')) + 1;
        $this->langfuse?->span(
            sessionId: (string) $input->chatId,
            turn: $turnNumber,
            model: $apiModel,
            messages: $messageHistory,
            usage: $reply->usage,
            startNs: $startNs,
            endNs: $endNs,
            extra: $reply->traceExtra ?? [],
        );

        return [$userMessage, $this->assistantPayload($aiMessageId, $input->chatId, $reply)];
    }

    public function retryMessage(\App\Dto\Chat\RetryMessageInput $input): array
    {
        return $this->addMessage(new AddChatMessageInput($input->chatId, $input->userId, ''), $input->messageId);
    }

    /** Answers the latest real question again with the current research evidence; no new user message is saved. */
    public function continueMessage(\App\Dto\Chat\RetryMessageInput $input): array
    {
        $chat = $this->chatRepository->findById($input->chatId);

        if (!$chat) {
            throw new NotFoundException('Chat not found');
        }

        if ((int)$chat['user_id'] !== $input->userId) {
            throw new NotFoundException('Chat not found');
        }

        $history = $this->chatRepository->findMessagesByChatId($input->chatId);
        $targetIndex = null;
        foreach ($history as $index => $message) {
            if ($message['role'] !== 'user') {
                continue;
            }
            $targetIndex = (int)$message['id'] === $input->messageId ? $index : null;
        }
        if ($targetIndex === null) {
            throw new ValidationException('Kontynuować można wyłącznie ostatnie pytanie.');
        }

        [$selector, $client, $apiModel] = $this->resolveClient($chat);
        $this->research->evidence($input->userId, $input->chatId);
        $messageHistory = $this->historyForModel(array_slice($history, 0, $targetIndex + 1));

        $startNs = (int) hrtime(true);
        try {
            $isAgentChat = (($chat['mode'] ?? 'chat') === 'agent');
            $reply = $this->researchReply instanceof ResearchReplyGenerator
                ? $this->researchReply->generate($client, $messageHistory, $apiModel, $input->userId, $input->chatId, $isAgentChat)
                : $this->researchReply->generate($client, $messageHistory, $apiModel, $input->userId, $input->chatId);
            $aiMessageId = $this->chatRepository->addMessage($input->chatId, 'assistant', $reply->text, $reply->images, $reply->kind);
            $this->recordUsage($aiMessageId, $apiModel, $reply);
        } catch (\Throwable $e) {
            $this->logReplyFailure('AI continue failed', $e, $input->chatId, $input->userId, $selector);
            throw $e;
        }
        $endNs = (int) hrtime(true);

        $turnNumber = count(array_filter(array_slice($history, 0, $targetIndex + 1), static fn (array $m): bool => ($m['role'] ?? '') === 'user'));
        $this->langfuse?->span(
            sessionId: (string) $input->chatId,
            turn: $turnNumber,
            model: $apiModel,
            messages: $messageHistory,
            usage: $reply->usage,
            startNs: $startNs,
            endNs: $endNs,
            extra: $reply->traceExtra ?? [],
        );

        return $this->assistantPayload($aiMessageId, $input->chatId, $reply);
    }

    /**
     * Resolves an explicit user Allow/Deny decision for a paused agent tool run.
     *
     * @return array{approval_id: int, decision: string, message: array<string, mixed>}
     */
    public function decideAgentApproval(int $approvalId, int $userId, string $decision): array
    {
        if ($this->agentRunner === null || $this->agentApprovalRepository === null) {
            throw new ValidationException('Zatwierdzanie akcji agenta jest niedostępne.');
        }

        $pending = $this->agentApprovalRepository->findByIdForUser($approvalId, $userId);
        if ($pending === null) {
            throw new NotFoundException('Nie znaleziono oczekującej akcji do zatwierdzenia.');
        }

        $chatId = (int) $pending['chat_id'];
        $chat = $this->chatRepository->findById($chatId);
        if (!$chat || (int) $chat['user_id'] !== $userId) {
            throw new NotFoundException('Chat not found');
        }

        [$selector, $client, $apiModel] = $this->resolveClient($chat);
        if (!$client instanceof \App\Infrastructure\AI\AgentToolClientInterface) {
            throw new ValidationException('Wybrany model nie obsługuje wywołań narzędzi agenta.');
        }

        $context = new \App\Dto\Agent\ToolContext(userId: $userId, chatId: $chatId);
        try {
            $reply = $this->agentRunner->resumeAfterDecision($approvalId, $decision, $client, $context);
            $aiMessageId = $this->chatRepository->addMessage($chatId, 'assistant', $reply->text, $reply->images, $reply->kind);
            $this->recordUsage($aiMessageId, $apiModel, $reply);
        } catch (\Throwable $e) {
            $this->logReplyFailure('Agent approval resume failed', $e, $chatId, $userId, $selector);
            throw $e;
        }

        return [
            'approval_id' => $approvalId,
            'decision' => strtolower(trim($decision)),
            'message' => $this->assistantPayload($aiMessageId, $chatId, $reply),
        ];
    }

    /**
     * Returns recent decrypted audit log entries for the authenticated user.
     *
     * @return list<array<string, mixed>>
     */
    public function getAgentAuditLog(int $userId, int $limit = 50): array
    {
        if ($this->agentAuditRepository === null) {
            return [];
        }

        return $this->agentAuditRepository->findRecentForUser($userId, $limit);
    }

    /**
     * @return list<array{id: int, category: string, title: string, content: string, created_at: string, updated_at: string}>
     */
    public function listAgentMemory(int $userId): array
    {
        if ($this->agentMemoryRepository === null) {
            return [];
        }

        return $this->agentMemoryRepository->listForUser($userId);
    }

    /**
     * @return array{id: int, category: string, title: string, content: string, created_at: string, updated_at: string}
     */
    public function createAgentMemory(int $userId, string $category, string $title, string $content): array
    {
        if ($this->agentMemoryRepository === null) {
            throw new ValidationException('Pamięć agenta nie jest dostępna.');
        }

        return $this->agentMemoryRepository->create($userId, $category, $title, $content);
    }

    /**
     * @return array{id: int, category: string, title: string, content: string, created_at: string, updated_at: string}
     */
    public function updateAgentMemory(int $id, int $userId, string $category, string $title, string $content): array
    {
        if ($this->agentMemoryRepository === null) {
            throw new ValidationException('Pamięć agenta nie jest dostępna.');
        }

        $updated = $this->agentMemoryRepository->updateForUser($id, $userId, $category, $title, $content);
        if ($updated === null) {
            throw new NotFoundException('Nie znaleziono wpisu pamięci.');
        }

        return $updated;
    }

    public function deleteAgentMemory(int $id, int $userId): void
    {
        if ($this->agentMemoryRepository === null) {
            throw new ValidationException('Pamięć agenta nie jest dostępna.');
        }

        if (!$this->agentMemoryRepository->deleteForUser($id, $userId)) {
            throw new NotFoundException('Nie znaleziono wpisu pamięci.');
        }
    }

    /** @return list<string> */
    public function getAgentAllowedProviders(): array
    {
        return array_values(array_map(
            static fn (string $provider): string => strtolower(trim($provider)),
            $this->agentAllowedProviders,
        ));
    }

    private function assertAgentProviderAllowed(string $modelSelector): void
    {
        $provider = str_contains($modelSelector, ':')
            ? strtolower(trim(explode(':', $modelSelector, 2)[0]))
            : 'ovh';

        if (!in_array($provider, $this->getAgentAllowedProviders(), true)) {
            throw new ValidationException('W zakładce Moi Agenci dozwolone są wyłącznie modele Claude (Anthropic), Google (Gemini) i OpenAI (ChatGPT).');
        }
    }

    /**
     * Returns daily resource consumption, limits, and active tools for the "Moi Agenci" view.
     *
     * @return array{tokens_today: int, daily_token_budget: int, writes_today: int, daily_write_limit: int, tools: list<array{name: string, description: string, risk: string}>}
     */
    public function getAgentResources(int $userId): array
    {
        $usageByModel = $this->chatUsageRepository?->sumUsageByModelToday() ?? [];
        $estimatedCost = (new AgentCostEstimator())->estimateUsd($usageByModel);

        return [
            'tokens_today' => $this->chatUsageRepository?->sumTokensToday() ?? 0,
            'daily_token_budget' => $this->agentRunner?->dailyTokenBudget($userId) ?? AgentRunner::DEFAULT_DAILY_TOKEN_BUDGET,
            'estimated_cost_today_usd' => $estimatedCost,
            'writes_today' => $this->agentAuditRepository?->countExecutedWritesToday() ?? 0,
            'daily_write_limit' => $this->agentRunner?->dailyWriteLimit() ?? ApprovalPolicy::DEFAULT_DAILY_WRITE_LIMIT,
            'tools' => $this->agentRunner?->interactiveToolSummaries() ?? [],
        ];
    }

    /**
     * Grants +50 000 extra agent tokens for today, strictly scoped to the authenticated user.
     *
     * @return array{tokens_today: int, daily_token_budget: int, writes_today: int, daily_write_limit: int, tools: list<array{name: string, description: string, risk: string}>}
     */
    public function addExtraAgentTokens(int $userId): array
    {
        if ($this->agentBudgetRepository === null) {
            throw new ValidationException('Zwiększanie budżetu tokenów nie jest dostępne.');
        }

        $this->agentBudgetRepository->addExtraTokensToday($userId, \App\Repository\AgentBudgetRepository::GRANT_STEP);

        return $this->getAgentResources($userId);
    }

    /**
     * @param array<string, mixed> $chat
     * @return array{0: string, 1: AiClientInterface, 2: string}
     */
    private function resolveClient(array $chat): array
    {
        $selector = $this->resolveModel($chat['model'] ?? null);
        $registered = $this->usesRegistry($selector) ? $this->modelRegistry->resolve($selector) : null;
        $client = $registered !== null ? $this->modelRegistry->clientFor($registered) : $this->ovhAiClient;
        $apiModel = $registered?->idModel ?? $selector;

        return [$selector, $client, $apiModel];
    }

    private function logReplyFailure(string $message, \Throwable $e, int $chatId, int $userId, string $selector): void
    {
        $this->logger->error($message, [
            'chat_id' => $chatId,
            'user_id' => $userId,
            'model' => $selector,
            'reason' => $e instanceof AiConnectionException ? $e->reason : 'internal_error',
            'type' => get_class($e),
            'origin' => basename($e->getFile()).':'.$e->getLine(),
            'line' => $e->getLine(),
            'code' => $e->getCode(),
        ]);
    }

    /** @return array<string, mixed> */
    private function assistantPayload(int $id, int $chatId, AiReply $reply): array
    {
        $assistantMessage = [
            'id' => $id,
            'chat_id' => $chatId,
            'role' => 'assistant',
            'content' => $reply->text,
            'kind' => $reply->kind,
            'created_at' => date('Y-m-d H:i:s'),
        ];
        if ($reply->images !== []) {
            $assistantMessage['images'] = $reply->images;
        }
        if ($reply->search !== null) {
            $assistantMessage['search'] = $reply->search;
        }
        if ($reply->tools !== []) {
            $assistantMessage['tools'] = $reply->tools;
        }
        if ($reply->pendingApproval !== null) {
            $assistantMessage['pending_approval'] = $reply->pendingApproval;
        }
        if ($reply->tainted) {
            $assistantMessage['tainted'] = true;
        }
        $assistantMessage['usage'] = $this->normalizeUsage($reply);

        return $assistantMessage;
    }

    /** @param list<array{id: int, role: string, content: string, kind?: string, images?: list<string>}> $messages */
    private function historyForModel(array $messages): array
    {
        return $this->historyCompactor->compact($messages);
    }

    private function resolveModel(?string $model): string
    {
        if ($model !== null && $this->usesRegistry($model)) {
            return $model;
        }
        if ($model !== null && (new \App\Dto\Chat\ModelSelector($model))->isLegacyGlm()) {
            throw new AiConnectionException('model_unavailable');
        }
        return \App\Infrastructure\AI\OvhModelDefaults::resolve(
            $model,
            \App\Infrastructure\AI\OvhModelDefaults::resolve($this->ovhAiClient->getDefaultModel())
        );
    }

    private function usesRegistry(string $model): bool
    {
        return (new \App\Dto\Chat\ModelSelector($model))->isRegistry();
    }

    private function modelContent(string $text, array $images): string|array
    {
        return HistoryCompactor::modelContent($text, $images);
    }

    /**
     * @param list<array<string, mixed>> $messages
     * @return list<array<string, mixed>>
     */
    private function attachUsageToMessages(array $messages): array
    {
        $assistantMessageIds = [];
        foreach ($messages as $msg) {
            if (($msg['role'] ?? null) === 'assistant') {
                $assistantMessageIds[] = (int) $msg['id'];
            }
        }

        $usages = $this->chatUsageRepository?->findByMessageIds($assistantMessageIds) ?? [];

        foreach ($messages as &$msg) {
            if (($msg['role'] ?? null) === 'assistant') {
                $msg['usage'] = $usages[(int) $msg['id']] ?? null;
            }
        }
        unset($msg);

        return $messages;
    }

    private function recordUsage(int $aiMessageId, string $model, AiReply $reply): void
    {
        $usage = $this->normalizeUsage($reply);
        if ($usage === null) {
            return;
        }

        $this->chatUsageRepository?->save(
            $aiMessageId,
            $model,
            $usage['prompt_tokens'],
            $usage['completion_tokens'],
        );
    }

    /** @return array{prompt_tokens: int, completion_tokens: int}|null */
    private function normalizeUsage(AiReply $reply): ?array
    {
        if ($reply->usage === null) {
            return null;
        }

        return [
            'prompt_tokens' => (int) ($reply->usage['prompt_tokens'] ?? $reply->usage['input_tokens'] ?? 0),
            'completion_tokens' => (int) ($reply->usage['completion_tokens'] ?? $reply->usage['output_tokens'] ?? 0),
        ];
    }
}
