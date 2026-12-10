<?php

declare(strict_types=1);

namespace App\Dto\Agent;

/** Provider-agnostic representation of a single tool invocation requested by a model. */
final readonly class ToolCall
{
    /**
     * @param array<string, mixed> $arguments
     * @param array<string, mixed> $metadata
     */
    public function __construct(
        public string $callId,
        public string $name,
        public array $arguments,
        public array $metadata = [],
    ) {
    }
}
