<?php

declare(strict_types=1);

namespace App\Infrastructure\Approval;

/**
 * Channel used to obtain explicit Allow/Deny decisions for mutating agent tool calls.
 */
interface ApprovalGatewayInterface
{
    public const DECISION_ALLOW = 'allow';
    public const DECISION_DENY = 'deny';

    public function isConfigured(): bool;

    /**
     * Requests an explicit Allow/Deny decision and returns either 'allow' or 'deny'.
     *
     * @param array<string, mixed> $arguments
     */
    public function requestDecision(
        int $approvalId,
        string $toolName,
        string $risk,
        array $arguments,
        int $timeoutSeconds = 600,
    ): string;
}
