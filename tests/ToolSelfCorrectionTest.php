<?php

declare(strict_types=1);

namespace Tests;

use App\Dto\Agent\AgentModelReply;
use App\Dto\Agent\ToolContext;
use App\Dto\Agent\ToolResult;
use App\Dto\Agent\ToolRisk;
use App\Infrastructure\AI\AgentToolClientInterface;
use App\Infrastructure\AI\ToolCallParser;
use App\Infrastructure\Database\MigrationRunner;
use App\Infrastructure\DataProtection\DataProtectionMigration;
use App\Infrastructure\DataProtection\SodiumDataCipher;
use App\Infrastructure\Tools\AgentToolInterface;
use App\Infrastructure\Tools\ToolRegistry;
use App\Infrastructure\Tools\ToolSchemaValidator;
use App\Repository\AgentApprovalRepository;
use App\Repository\AgentAuditRepository;
use App\Service\AgentRunner;
use App\Service\ApprovalPolicy;
use PDO;
use PHPUnit\Framework\TestCase;

final class ToolSelfCorrectionTest extends TestCase
{
    public function testValidatorDropsOptionalNullAndCoercesSafeIntegers(): void
    {
        $validator = new ToolSchemaValidator();
        $schema = [
            'type' => 'object',
            'properties' => [
                'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 50],
                'days' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 31],
                'filter' => ['type' => 'string'],
            ],
            'required' => ['limit'],
            'additionalProperties' => false,
        ];

        $validated = $validator->validate([
            'limit' => '10',
            'days' => 7.0,
            'filter' => null,
        ], $schema);

        $this->assertSame(['limit' => 10, 'days' => 7], $validated);
    }

    public function testAgentRunnerRecoversFromInvalidToolCallInsteadOfThrowing503(): void
    {
        $pdo = new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        (new MigrationRunner($pdo))->run();
        $cipher = new SodiumDataCipher(str_repeat('c', 64));
        (new DataProtectionMigration($pdo, $cipher))->run();
        $pdo->exec("INSERT INTO users (id, email, password_hash, created_at) VALUES (1, 'u@example.com', 'h', '2026-12-15 00:00:00')");

        $tool = new class () implements AgentToolInterface {
            public function name(): string
            {
                return 'demo_list';
            }

            public function description(): string
            {
                return 'Demo list';
            }

            public function risk(): ToolRisk
            {
                return ToolRisk::Read;
            }

            public function schema(): array
            {
                return [
                    'type' => 'object',
                    'properties' => ['limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 20]],
                    'required' => ['limit'],
                    'additionalProperties' => false,
                ];
            }

            public function producesUntrustedData(): bool
            {
                return false;
            }

            public function execute(array $arguments, ToolContext $context): ToolResult
            {
                return new ToolResult('', 'demo_list', ['items' => ['zadanie-1'], 'limit' => $arguments['limit']]);
            }
        };

        $registry = new ToolRegistry([$tool]);
        $client = new class ($registry) implements AgentToolClientInterface {
            private int $turn = 0;

            public function __construct(private readonly ToolRegistry $registry)
            {
            }

            public function generate(array $messages, ?string $model = null): string
            {
                return '';
            }

            public function generateWithToolCalls(array $messages, ToolRegistry $tools, string $model): AgentModelReply
            {
                $this->turn++;
                if ($this->turn === 1) {
                    // Model hallucinates a non-existent tool on turn 1.
                    return new AgentModelReply(
                        toolCall: ToolCallParser::parse($this->registry, 'c1', 'nonexistent_tool', []),
                    );
                }
                if ($this->turn === 2) {
                    // Model sees the invalid_tool_call feedback and corrects itself!
                    $last = $messages[count($messages) - 1];
                    $result = $last['result'] ?? null;
                    if (!$result instanceof ToolResult || $result->status !== ToolResult::STATUS_ERROR) {
                        throw new \RuntimeException('Expected error ToolResult feedback for self-correction');
                    }
                    return new AgentModelReply(
                        toolCall: ToolCallParser::parse($this->registry, 'c2', 'demo_list', ['limit' => '5']),
                    );
                }

                return new AgentModelReply(text: 'Gotowe: zadanie-1');
            }
        };

        $runner = new AgentRunner(
            $registry,
            approvalPolicy: new ApprovalPolicy(),
            approvalRepository: new AgentApprovalRepository($pdo, $cipher),
            auditRepository: new AgentAuditRepository($pdo, $cipher),
        );

        $reply = $runner->run(
            $client,
            [['role' => 'user', 'content' => 'Pokaż listę']],
            'google:gemini-flash-latest',
            new ToolContext(userId: 1, chatId: 1),
        );

        $this->assertSame('Gotowe: zadanie-1', $reply->text);
        $this->assertCount(2, $reply->tools);
        $this->assertSame('error', $reply->tools[0]['status']);
        $this->assertSame('ok', $reply->tools[1]['status']);
    }
}
