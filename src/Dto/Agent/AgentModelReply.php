<?php

declare(strict_types=1);

namespace App\Dto\Agent;

/** Provider-agnostic single-turn model output for AgentRunner (either final text or one ToolCall). */
final readonly class AgentModelReply
{
    /**
     * @param list<string> $images
     * @param array<string, mixed>|null $usage
     */
    public function __construct(
        public string $text = '',
        public ?ToolCall $toolCall = null,
        public array $images = [],
        public ?array $usage = null,
    ) {
    }
}
