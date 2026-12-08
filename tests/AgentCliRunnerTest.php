<?php

declare(strict_types=1);

namespace Tests;

use App\Dto\Agent\AgentModelReply;
use App\Dto\Agent\ToolCall;
use App\Dto\Agent\ToolContext;
use App\Dto\Agent\ToolResult;
use App\Dto\Agent\ToolRisk;
use App\Infrastructure\AI\AgentToolClientInterface;
use App\Infrastructure\Approval\ApprovalGatewayInterface;
use App\Infrastructure\Database\MigrationRunner;
use App\Infrastructure\DataProtection\DataProtectionMigration;
use App\Infrastructure\DataProtection\SodiumDataCipher;
use App\Infrastructure\Tools\AgentToolInterface;
use App\Infrastructure\Tools\ToolRegistry;
use App\Repository\AgentApprovalRepository;
use App\Repository\AgentAuditRepository;
use App\Service\AgentCliRunner;
use App\Service\AgentRunner;
use App\Service\ApprovalPolicy;
use PDO;
use PHPUnit\Framework\TestCase;

final class AgentCliRunnerTest extends TestCase
{
    private PDO $pdo;
    private SodiumDataCipher $cipher;
    private AgentApprovalRepository $approvals;
    private AgentAuditRepository $audit;
    private string $lockFile;

    protected function setUp(): void
    {
        $this->pdo = new PDO('sqlite::memory:');
        $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        (new MigrationRunner($this->pdo))->run();

        $this->cipher = new SodiumDataCipher(str_repeat('b2', 32));
        (new DataProtectionMigration($this->pdo, $this->cipher))->initializeEmptyDatabase();

        $this->approvals = new AgentApprovalRepository($this->pdo, $this->cipher);
        $this->audit = new AgentAuditRepository($this->pdo, $this->cipher);
        $this->lockFile = sys_get_temp_dir().'/virral-agent-cli-test-'.uniqid('', true).'.lock';
    }

    protected function tearDown(): void
    {
        if (is_file($this->lockFile)) {
            @unlink($this->lockFile);
        }
    }

    public function testCliRunUsesGatewayApprovalExecutesWriteAndLogsToSharedAudit(): void
    {
        $executed = [];
        $writeTool = new class ($executed) implements AgentToolInterface {
            /** @var list<array<string, mixed>> */
            public array $executed;

            public function __construct(array &$executed)
            {
                $this->executed = &$executed;
            }

            public function name(): string
            {
                return 'todoist_add_task';
            }

            public function description(): string
            {
                return 'Add Todoist task';
            }

            public function schema(): array
            {
                return ['type' => 'object', 'properties' => [], 'required' => [], 'additionalProperties' => false];
            }

            public function risk(): ToolRisk
            {
                return ToolRisk::Write;
            }

            public function producesUntrustedData(): bool
            {
                return false;
            }

            public function execute(array $arguments, ToolContext $context): ToolResult
            {
                $this->executed[] = $arguments;
                return new ToolResult('', 'todoist_add_task', ['created' => true, 'content' => $arguments['content'] ?? ''], false, ToolResult::STATUS_OK);
            }
        };

        $client = new class () implements AgentToolClientInterface {
            private int $turn = 0;

            public function generate(array $messages, ?string $model = null): string
            {
                return '';
            }

            public function generateWithToolCalls(array $messages, ToolRegistry $tools, string $model): AgentModelReply
            {
                $this->turn++;
                if ($this->turn === 1) {
                    return new AgentModelReply('', toolCall: new ToolCall('cli_call_1', 'todoist_add_task', ['content' => 'Kupić kawę z crona']));
                }

                return new AgentModelReply('Zadanie dodane po zgodzie z Telegrama.');
            }
        };

        $gatewayCalls = [];
        $gateway = new class ($gatewayCalls) implements ApprovalGatewayInterface {
            /** @var list<array<string, mixed>> */
            public array $calls;

            public function __construct(array &$calls)
            {
                $this->calls = &$calls;
            }

            public function isConfigured(): bool
            {
                return true;
            }

            public function requestDecision(int $approvalId, string $toolName, string $risk, array $arguments, int $timeoutSeconds = 600): string
            {
                $this->calls[] = ['id' => $approvalId, 'tool' => $toolName, 'args' => $arguments];
                return self::DECISION_ALLOW;
            }
        };

        $runner = new AgentRunner(
            registry: new ToolRegistry([$writeTool]),
            approvalPolicy: new ApprovalPolicy(15, $this->audit),
            approvalRepository: $this->approvals,
            auditRepository: $this->audit,
        );
        $cli = new AgentCliRunner($runner, $gateway, $this->lockFile, 600);

        $result = $cli->runWithLock($client, 'Dodaj zadanie: Kupić kawę z crona', 'deepseek-flash', 1);

        self::assertSame(AgentCliRunner::EXIT_OK, $result['exit_code']);
        self::assertSame('Zadanie dodane po zgodzie z Telegrama.', $result['text']);
        self::assertCount(1, $gatewayCalls);
        self::assertCount(1, $executed);
        self::assertSame('Kupić kawę z crona', $executed[0]['content']);

        // Shared encrypted audit log must contain the CLI run so it shows up in /agents UI.
        $entries = $this->audit->findRecentForUser(1);
        self::assertCount(1, $entries);
        self::assertSame('cli', $entries[0]['mode']);
        self::assertSame('allow', $entries[0]['decision']);
        self::assertSame('ok', $entries[0]['status']);
        self::assertSame('Kupić kawę z crona', $entries[0]['arguments']['content']);
    }

    public function testFlockBlocksOverlappingCliExecution(): void
    {
        $lockHandle = fopen($this->lockFile, 'c+');
        self::assertIsResource($lockHandle);
        self::assertTrue(flock($lockHandle, LOCK_EX | LOCK_NB));

        $clientCalled = false;
        $client = new class ($clientCalled) implements AgentToolClientInterface {
            public bool $called;

            public function __construct(bool &$called)
            {
                $this->called = &$called;
            }

            public function generate(array $messages, ?string $model = null): string
            {
                $this->called = true;
                return '';
            }

            public function generateWithToolCalls(array $messages, ToolRegistry $tools, string $model): AgentModelReply
            {
                $this->called = true;
                return new AgentModelReply('Should not run');
            }
        };

        $gateway = new class () implements ApprovalGatewayInterface {
            public function isConfigured(): bool
            {
                return true;
            }

            public function requestDecision(int $approvalId, string $toolName, string $risk, array $arguments, int $timeoutSeconds = 600): string
            {
                return self::DECISION_DENY;
            }
        };

        $runner = new AgentRunner(new ToolRegistry([]));
        $cli = new AgentCliRunner($runner, $gateway, $this->lockFile, 600);

        try {
            $result = $cli->runWithLock($client, 'Test', 'deepseek-flash', 1);
            self::assertSame(AgentCliRunner::EXIT_LOCKED, $result['exit_code']);
            self::assertSame('locked', $result['status']);
            self::assertFalse($clientCalled);
        } finally {
            flock($lockHandle, LOCK_UN);
            fclose($lockHandle);
        }
    }
}
