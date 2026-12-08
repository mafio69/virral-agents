<?php

declare(strict_types=1);

namespace App\Repository;

use App\Exception\ValidationException;
use PDO;

/**
 * Per-user daily extra agent token grants (+50 000 tokens per explicit user click).
 */
final readonly class AgentBudgetRepository
{
    public const GRANT_STEP = 50000;
    public const MAX_EXTRA_PER_DAY = 1000000;

    public function __construct(private PDO $pdo)
    {
    }

    public function sumExtraTokensToday(int $userId, ?string $day = null): int
    {
        if ($userId <= 0) {
            return 0;
        }
        $targetDay = $day ?? date('Y-m-d');
        $stmt = $this->pdo->prepare(
            'SELECT COALESCE(SUM(extra_tokens), 0) FROM agent_budget_grants WHERE user_id = :user_id AND day = :day'
        );
        $stmt->execute(['user_id' => $userId, 'day' => $targetDay]);

        return (int) $stmt->fetchColumn();
    }

    public function addExtraTokensToday(int $userId, int $amount = self::GRANT_STEP, ?string $day = null): int
    {
        if ($userId <= 0) {
            throw new ValidationException('Nieprawidłowy użytkownik.');
        }
        $safeAmount = $amount > 0 ? $amount : self::GRANT_STEP;
        $targetDay = $day ?? date('Y-m-d');
        $currentExtra = $this->sumExtraTokensToday($userId, $targetDay);
        if ($currentExtra + $safeAmount > self::MAX_EXTRA_PER_DAY) {
            throw new ValidationException(sprintf(
                'Osiągnięto maksymalny dzienny limit dodatkowych tokenów (+%s).',
                number_format(self::MAX_EXTRA_PER_DAY, 0, ',', ' '),
            ));
        }

        $stmt = $this->pdo->prepare(
            'INSERT INTO agent_budget_grants (user_id, day, extra_tokens, created_at) VALUES (:user_id, :day, :extra_tokens, :created_at)'
        );
        $stmt->execute([
            'user_id' => $userId,
            'day' => $targetDay,
            'extra_tokens' => $safeAmount,
            'created_at' => date('Y-m-d H:i:s'),
        ]);

        return $currentExtra + $safeAmount;
    }
}
