<?php

declare(strict_types=1);

namespace App\Dto\Agent;

enum ToolRisk: string
{
    case Read = 'read';
    case ExternalRead = 'external_read';
    case Write = 'write';
    case Destructive = 'destructive';

    /** ExternalRead (WWW) and mutating tools always require explicit user approval. */
    public function requiresApprovalByDefault(): bool
    {
        return $this !== self::Read;
    }

    /** Mutating tools are stripped automatically once untrusted data enters the run. */
    public function isMutating(): bool
    {
        return $this === self::Write || $this === self::Destructive;
    }
}
