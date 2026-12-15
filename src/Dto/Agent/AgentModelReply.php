<?php

declare(strict_types=1);

namespace App\Dto\Agent;

/** Provider-agnostic single-turn model output for AgentRunner (either final text or one/many ToolCalls). */
final readonly class AgentModelReply
{
    /**
     * @param list<string> $images
     * @param array<string, mixed>|null $usage
     * @param list<ToolCall> $toolCalls
     */
    public function __construct(
        public string $text = '',
        public ?ToolCall $toolCall = null,
        public array $images = [],
        public ?array $usage = null,
        public array $toolCalls = [],
    ) {
    }

    /** @return list<ToolCall> */
    public function allToolCalls(): array
    {
        if ($this->toolCalls !== []) {
            return $this->toolCalls;
        }
        if ($this->toolCall !== null) {
            return [$this->toolCall];
        }

        return [];
    }
}
