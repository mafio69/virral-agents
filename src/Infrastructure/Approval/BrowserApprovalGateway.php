<?php

declare(strict_types=1);

namespace App\Infrastructure\Approval;

/**
 * Browser approval channel marker: browser runs pause in SQLite (waiting_approval)
 * and resume asynchronously via POST /api/agent/approvals/{id}/decision without blocking PHP-FPM.
 */
final readonly class BrowserApprovalGateway implements ApprovalGatewayInterface
{
    public function isConfigured(): bool
    {
        return true;
    }

    public function requestDecision(
        int $approvalId,
        string $toolName,
        string $risk,
        array $arguments,
        int $timeoutSeconds = 600,
    ): string {
        // Browser approvals are resolved asynchronously by HTTP endpoint; never block synchronously here.
        return self::DECISION_DENY;
    }
}
