<?php

declare(strict_types=1);

namespace App\Service;

use App\Dto\Agent\ToolRisk;
use App\Repository\AgentAuditRepository;

/**
 * Enforces tool risk policy:
 * - Read -> Auto
 * - ExternalRead / Write / Destructive -> always ASK (never remembered)
 * - Tainted run -> blocks Write / Destructive physically
 * - Daily write limit (default 15/day) -> blocks further Write / Destructive actions
 */
final readonly class ApprovalPolicy
{
    public const DEFAULT_DAILY_WRITE_LIMIT = 15;

    public const DECISION_AUTO = 'auto';
    public const DECISION_ASK = 'ask';
    public const DECISION_BLOCKED_TAINTED = 'blocked_tainted';
    public const DECISION_BLOCKED_DAILY_WRITE_LIMIT = 'blocked_daily_write_limit';

    public function __construct(
        private int $dailyWriteLimit = self::DEFAULT_DAILY_WRITE_LIMIT,
        private ?AgentAuditRepository $auditRepository = null,
    ) {
    }

    public function dailyWriteLimit(): int
    {
        return max(1, $this->dailyWriteLimit);
    }

    public function evaluate(ToolRisk $risk, bool $tainted = false, ?string $date = null): string
    {
        if ($tainted && $risk->isMutating()) {
            return self::DECISION_BLOCKED_TAINTED;
        }

        if ($risk === ToolRisk::Read) {
            return self::DECISION_AUTO;
        }

        if ($this->isMutating($risk) && $this->isDailyWriteLimitReached($date)) {
            return self::DECISION_BLOCKED_DAILY_WRITE_LIMIT;
        }

        return self::DECISION_ASK;
    }

    public function isDailyWriteLimitReached(?string $date = null): bool
    {
        if ($this->auditRepository === null) {
            return false;
        }

        return $this->auditRepository->countExecutedWritesToday($date) >= $this->dailyWriteLimit();
    }

    public function isMutating(ToolRisk $risk): bool
    {
        return $risk === ToolRisk::Write || $risk === ToolRisk::Destructive;
    }
}
