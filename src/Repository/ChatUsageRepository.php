<?php

declare(strict_types=1);

namespace App\Repository;

use PDO;

final readonly class ChatUsageRepository
{
    public function __construct(private PDO $pdo)
    {
    }

    public function save(int $messageId, string $model, int $promptTokens, int $completionTokens): void
    {
        $stmt = $this->pdo->prepare(
            'INSERT OR REPLACE INTO chat_usage (message_id, model, prompt_tokens, completion_tokens, created_at)
             VALUES (:message_id, :model, :prompt_tokens, :completion_tokens, :created_at)'
        );
        $stmt->execute([
            'message_id' => $messageId,
            'model' => $model,
            'prompt_tokens' => $promptTokens,
            'completion_tokens' => $completionTokens,
            'created_at' => date('Y-m-d H:i:s'),
        ]);
    }

    /**
     * @return array{message_id: int, model: string, prompt_tokens: int, completion_tokens: int, created_at: string}|null
     */
    public function findByMessageId(int $messageId): ?array
    {
        $stmt = $this->pdo->prepare(
            'SELECT message_id, model, prompt_tokens, completion_tokens, created_at FROM chat_usage WHERE message_id = :message_id'
        );
        $stmt->execute(['message_id' => $messageId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$row) {
            return null;
        }

        return [
            'message_id' => (int) $row['message_id'],
            'model' => (string) $row['model'],
            'prompt_tokens' => (int) $row['prompt_tokens'],
            'completion_tokens' => (int) $row['completion_tokens'],
            'created_at' => (string) $row['created_at'],
        ];
    }

    /**
     * @param list<int> $ids
     * @return array<int, array{prompt_tokens: int, completion_tokens: int}>
     */
    public function findByMessageIds(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $stmt = $this->pdo->prepare(
            "SELECT message_id, prompt_tokens, completion_tokens FROM chat_usage WHERE message_id IN ({$placeholders})"
        );
        $stmt->execute(array_values($ids));

        $result = [];
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $result[(int) $row['message_id']] = [
                'prompt_tokens' => (int) $row['prompt_tokens'],
                'completion_tokens' => (int) $row['completion_tokens'],
            ];
        }

        return $result;
    }

    /** Total prompt + completion tokens recorded on the given calendar day (YYYY-MM-DD). */
    public function sumTokensToday(?string $date = null): int
    {
        $dayPrefix = ($date ?? date('Y-m-d')).'%';
        $stmt = $this->pdo->prepare(
            'SELECT COALESCE(SUM(prompt_tokens + completion_tokens), 0) FROM chat_usage WHERE created_at LIKE :day_prefix'
        );
        $stmt->execute(['day_prefix' => $dayPrefix]);

        return (int) $stmt->fetchColumn();
    }

    /**
     * Groups today's token usage by model identifier for cost estimation.
     *
     * @return list<array{model: string, prompt_tokens: int, completion_tokens: int}>
     */
    public function sumUsageByModelToday(?string $date = null): array
    {
        $dayPrefix = ($date ?? date('Y-m-d')).'%';
        $stmt = $this->pdo->prepare(
            'SELECT model, COALESCE(SUM(prompt_tokens), 0) AS prompt_tokens, COALESCE(SUM(completion_tokens), 0) AS completion_tokens
             FROM chat_usage
             WHERE created_at LIKE :day_prefix
             GROUP BY model'
        );
        $stmt->execute(['day_prefix' => $dayPrefix]);

        $rows = [];
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $rows[] = [
                'model' => (string) $row['model'],
                'prompt_tokens' => (int) $row['prompt_tokens'],
                'completion_tokens' => (int) $row['completion_tokens'],
            ];
        }

        return $rows;
    }
}
