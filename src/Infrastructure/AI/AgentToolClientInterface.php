<?php

declare(strict_types=1);

namespace App\Infrastructure\AI;

use App\Dto\Agent\AgentModelReply;
use App\Infrastructure\Tools\ToolRegistry;

interface AgentToolClientInterface extends AiClientInterface
{
    /**
     * Runs one model turn with neutral tool declarations and neutral tool-turn history.
     *
     * @param list<array<string, mixed>> $messages
     */
    public function generateWithToolCalls(array $messages, ToolRegistry $tools, string $model): AgentModelReply;
}
