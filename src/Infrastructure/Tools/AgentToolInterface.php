<?php

declare(strict_types=1);

namespace App\Infrastructure\Tools;

use App\Dto\Agent\ToolContext;
use App\Dto\Agent\ToolResult;
use App\Dto\Agent\ToolRisk;

interface AgentToolInterface
{
    public function name(): string;

    public function description(): string;

    /** @return array<string, mixed> JSON Schema of input parameters (additionalProperties=false). */
    public function schema(): array;

    public function risk(): ToolRisk;

    /** True when output contains untrusted external content (WWW, email, external issues). */
    public function producesUntrustedData(): bool;

    /** @param array<string, mixed> $arguments */
    public function execute(array $arguments, ToolContext $context): ToolResult;
}
