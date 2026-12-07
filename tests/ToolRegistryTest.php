<?php

declare(strict_types=1);

namespace Tests;

use App\Dto\Agent\ToolContext;
use App\Dto\Agent\ToolResult;
use App\Dto\Agent\ToolRisk;
use App\Exception\AiConnectionException;
use App\Exception\ValidationException;
use App\Infrastructure\AI\WebTools;
use App\Infrastructure\Tools\AgentToolInterface;
use App\Infrastructure\Tools\ToolRegistry;
use App\Infrastructure\Tools\WebFetchTool;
use App\Infrastructure\Tools\WebSearchTool;
use PHPUnit\Framework\TestCase;

final class ToolRegistryTest extends TestCase
{
    public function testRegistersFormatsAndFiltersMutatingToolsWhenTainted(): void
    {
        $readTool = $this->stubTool('demo_read', ToolRisk::Read);
        $writeTool = $this->stubTool('demo_write', ToolRisk::Write);
        $destructiveTool = $this->stubTool('demo_delete', ToolRisk::Destructive);

        $registry = new ToolRegistry([$readTool, $writeTool, $destructiveTool]);

        self::assertTrue($registry->has('demo_read'));
        self::assertCount(3, $registry->definitions());
        self::assertSame('function', $registry->compat()[0]['type']);
        self::assertArrayHasKey('input_schema', $registry->anthropic()[0]);
        self::assertSame('function', $registry->responses()[0]['type']);

        $tainted = $registry->forContext(tainted: true);
        self::assertTrue($tainted->has('demo_read'));
        self::assertFalse($tainted->has('demo_write'));
        self::assertFalse($tainted->has('demo_delete'));
    }

    public function testRejectsDuplicateToolNames(): void
    {
        $registry = new ToolRegistry([$this->stubTool('demo_read', ToolRisk::Read)]);

        $this->expectException(ValidationException::class);
        $registry->register($this->stubTool('demo_read', ToolRisk::Read));
    }

    public function testDecodesJsonStringArgumentsAndRejectsUnknownTool(): void
    {
        $registry = new ToolRegistry([$this->stubTool('demo_read', ToolRisk::Read)]);
        $validated = $registry->validateArguments('demo_read', '{"query":"test"}');

        self::assertSame(['query' => 'test'], $validated);

        $this->expectException(ValidationException::class);
        $registry->get('non_existent');
    }

    public function testWebToolsRegressionPreservesAskExternalReadContract(): void
    {
        $search = new WebSearchTool();
        $fetch = new WebFetchTool();

        self::assertSame(ToolRisk::ExternalRead, $search->risk());
        self::assertTrue($search->risk()->requiresApprovalByDefault());
        self::assertTrue($search->producesUntrustedData());
        self::assertSame(ToolRisk::ExternalRead, $fetch->risk());
        self::assertTrue($fetch->risk()->requiresApprovalByDefault());
        self::assertTrue($fetch->producesUntrustedData());

        $defs = WebTools::definitions();
        self::assertCount(2, $defs);
        self::assertSame('web_search', $defs[0]['name']);
        self::assertSame('web_fetch', $defs[1]['name']);

        self::assertSame(
            ['kind' => 'search', 'query' => 'Slim PHP'],
            WebTools::request('web_search', '{"query":"Slim PHP"}')
        );
        self::assertSame(
            ['kind' => 'fetch', 'url' => 'https://example.org/'],
            WebTools::request('web_fetch', ['url' => ' https://example.org/ '])
        );

        $this->expectException(AiConnectionException::class);
        WebTools::request('web_search', ['query' => '   ']);
    }

    private function stubTool(string $name, ToolRisk $risk): AgentToolInterface
    {
        return new readonly class ($name, $risk) implements AgentToolInterface {
            public function __construct(private string $toolName, private ToolRisk $toolRisk)
            {
            }

            public function name(): string
            {
                return $this->toolName;
            }

            public function description(): string
            {
                return 'Stub tool';
            }

            public function schema(): array
            {
                return [
                    'type' => 'object',
                    'properties' => ['query' => ['type' => 'string']],
                    'required' => [],
                    'additionalProperties' => false,
                ];
            }

            public function risk(): ToolRisk
            {
                return $this->toolRisk;
            }

            public function producesUntrustedData(): bool
            {
                return false;
            }

            public function execute(array $arguments, ToolContext $context): ToolResult
            {
                return new ToolResult('', $this->toolName, ['ok' => true]);
            }
        };
    }
}
