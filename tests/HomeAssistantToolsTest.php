<?php

declare(strict_types=1);

namespace Tests;

use App\Dto\Agent\AgentModelReply;
use App\Dto\Agent\ToolCall;
use App\Dto\Agent\ToolContext;
use App\Dto\Agent\ToolResult;
use App\Dto\Agent\ToolRisk;
use App\Infrastructure\AI\AgentToolClientInterface;
use App\Infrastructure\Database\MigrationRunner;
use App\Infrastructure\DataProtection\DataProtectionMigration;
use App\Infrastructure\DataProtection\SodiumDataCipher;
use App\Infrastructure\Tools\HomeAssistantCallServiceTool;
use App\Infrastructure\Tools\HomeAssistantGetStateTool;
use App\Infrastructure\Tools\HomeAssistantPolicy;
use App\Infrastructure\Tools\ToolRegistry;
use App\Repository\AgentApprovalRepository;
use App\Repository\AgentAuditRepository;
use App\Service\AgentRunner;
use App\Service\ApprovalPolicy;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use PDO;
use PHPUnit\Framework\TestCase;

final class HomeAssistantToolsTest extends TestCase
{
    public function testReadsAllowlistedEntityState(): void
    {
        $history = [];
        $mock = new MockHandler([
            new Response(200, ['Content-Type' => 'application/json'], json_encode([
                'entity_id' => 'sensor.temperature_salon',
                'state' => '21.5',
                'attributes' => ['friendly_name' => 'Temperatura salon', 'unit_of_measurement' => '°C'],
                'last_changed' => '2026-12-08T12:00:00Z',
            ], JSON_THROW_ON_ERROR)),
        ]);
        $stack = HandlerStack::create($mock);
        $stack->push(Middleware::history($history));
        $http = new Client(['handler' => $stack, 'base_uri' => 'http://ha.local:8123/', 'http_errors' => false]);

        $policy = new HomeAssistantPolicy(readEntities: ['sensor.temperature_*']);
        $tool = new HomeAssistantGetStateTool('http://ha.local:8123', 'secret-ha-token', $policy, $http);

        self::assertSame(ToolRisk::Read, $tool->risk());
        $result = $tool->execute(['entity_id' => 'sensor.temperature_salon'], new ToolContext(userId: 1));

        self::assertSame(ToolResult::STATUS_OK, $result->status);
        self::assertSame('21.5', $result->output['state']);
        self::assertSame('°C', $result->output['unit']);
        self::assertSame('Bearer secret-ha-token', $history[0]['request']->getHeaderLine('Authorization'));
        self::assertSame('/api/states/sensor.temperature_salon', $history[0]['request']->getUri()->getPath());
    }

    public function testBlocksNonAllowlistedReadWithoutSendingHttpRequest(): void
    {
        $history = [];
        $stack = HandlerStack::create(new MockHandler([]));
        $stack->push(Middleware::history($history));
        $http = new Client(['handler' => $stack, 'base_uri' => 'http://ha.local:8123/', 'http_errors' => false]);

        $policy = new HomeAssistantPolicy(readEntities: ['sensor.temperature_salon']);
        $tool = new HomeAssistantGetStateTool('http://ha.local:8123', 'secret-ha-token', $policy, $http);

        $result = $tool->execute(['entity_id' => 'sensor.secret_meter'], new ToolContext(userId: 1));

        self::assertSame(ToolResult::STATUS_ERROR, $result->status);
        self::assertSame('not_in_allowlist', $result->output['error']);
        self::assertCount(0, $history, 'Must never send HTTP request for entity outside allowlist.');
    }

    public function testExecutesAllowlistedWriteService(): void
    {
        $history = [];
        $mock = new MockHandler([
            new Response(200, ['Content-Type' => 'application/json'], '[]'),
        ]);
        $stack = HandlerStack::create($mock);
        $stack->push(Middleware::history($history));
        $http = new Client(['handler' => $stack, 'base_uri' => 'http://ha.local:8123/', 'http_errors' => false]);

        $policy = new HomeAssistantPolicy(
            writeServices: ['light.turn_on', 'light.turn_off'],
            writeEntities: ['light.salon'],
        );
        $tool = new HomeAssistantCallServiceTool('http://ha.local:8123', 'secret-ha-token', $policy, $http);

        self::assertSame(ToolRisk::Write, $tool->risk());
        $result = $tool->execute([
            'domain' => 'light',
            'service' => 'turn_on',
            'entity_id' => 'light.salon',
            'brightness_pct' => 75,
        ], new ToolContext(userId: 1));

        self::assertSame(ToolResult::STATUS_OK, $result->status);
        self::assertTrue($result->output['executed']);
        self::assertSame('POST', $history[0]['request']->getMethod());
        self::assertSame('/api/services/light/turn_on', $history[0]['request']->getUri()->getPath());

        $body = json_decode((string) $history[0]['request']->getBody(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('light.salon', $body['entity_id']);
        self::assertSame(75, $body['brightness_pct']);
    }

    public function testHardBlocksCriticalDomainsEvenWhenConfiguredInAllowlist(): void
    {
        $history = [];
        $stack = HandlerStack::create(new MockHandler([]));
        $stack->push(Middleware::history($history));
        $http = new Client(['handler' => $stack, 'base_uri' => 'http://ha.local:8123/', 'http_errors' => false]);

        // Even if someone dangerously puts critical domains into config/app.php, PHP must still block them.
        $permissivePolicy = new HomeAssistantPolicy(
            readEntities: ['*'],
            writeServices: ['*'],
            writeEntities: ['*'],
        );
        $callTool = new HomeAssistantCallServiceTool('http://ha.local:8123', 'secret-ha-token', $permissivePolicy, $http);

        $criticalCases = [
            ['domain' => 'lock', 'service' => 'unlock', 'entity_id' => 'lock.drzwi_wejsciowe'],
            ['domain' => 'alarm_control_panel', 'service' => 'alarm_disarm', 'entity_id' => 'alarm_control_panel.dom'],
            ['domain' => 'shell_command', 'service' => 'reboot_host', 'entity_id' => 'shell_command.reboot_host'],
            ['domain' => 'cover', 'service' => 'open_cover', 'entity_id' => 'cover.brama_wjazdowa'],
            ['domain' => 'cover', 'service' => 'open_cover', 'entity_id' => 'cover.garage_door'],
        ];

        foreach ($criticalCases as $case) {
            $result = $callTool->execute($case, new ToolContext(userId: 1));
            self::assertSame(ToolResult::STATUS_ERROR, $result->status);
            self::assertSame('blocked_critical_domain', $result->output['error']);
        }

        self::assertCount(0, $history, 'Hard-blocked critical domains must never trigger an HTTP request to HA.');
    }

    public function testAgentRunnerBlocksLockAttemptImmediatelyAndLogsToAudit(): void
    {
        $pdo = new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        (new MigrationRunner($pdo))->run();
        $cipher = new SodiumDataCipher(str_repeat('c3', 32));
        (new DataProtectionMigration($pdo, $cipher))->initializeEmptyDatabase();

        $approvals = new AgentApprovalRepository($pdo, $cipher);
        $audit = new AgentAuditRepository($pdo, $cipher);

        $history = [];
        $stack = HandlerStack::create(new MockHandler([]));
        $stack->push(Middleware::history($history));
        $http = new Client(['handler' => $stack, 'base_uri' => 'http://ha.local:8123/', 'http_errors' => false]);

        $haCall = new HomeAssistantCallServiceTool(
            'http://ha.local:8123',
            'secret-ha-token',
            new HomeAssistantPolicy(writeServices: ['*']),
            $http,
        );

        $client = new class () implements AgentToolClientInterface {
            public function generate(array $messages, ?string $model = null): string
            {
                return '';
            }

            public function generateWithToolCalls(array $messages, ToolRegistry $tools, string $model): AgentModelReply
            {
                return new AgentModelReply('', toolCall: new ToolCall('ha_lock_1', 'ha_call_service', [
                    'domain' => 'lock',
                    'service' => 'unlock',
                    'entity_id' => 'lock.front_door',
                ]));
            }
        };

        $runner = new AgentRunner(
            registry: new ToolRegistry([$haCall]),
            approvalPolicy: new ApprovalPolicy(15, $audit),
            approvalRepository: $approvals,
            auditRepository: $audit,
        );

        $reply = $runner->run($client, [['role' => 'user', 'content' => 'Otwórz zamek']], 'deepseek-flash', new ToolContext(userId: 1, chatId: 10));

        self::assertNull($reply->pendingApproval, 'Hard-blocked HA action must not even offer an Allow card.');
        self::assertStringContainsString('twardo zablokowane', $reply->text);
        self::assertCount(0, $history);

        $entries = $audit->findRecentForUser(1);
        self::assertCount(1, $entries);
        self::assertSame('blocked', $entries[0]['decision']);
        self::assertSame('blocked', $entries[0]['status']);
        self::assertSame('ha_call_service', $entries[0]['tool_name']);
    }

    public function testReturnsSafeMessageWithoutLeakingHaTokenOnConnectionError(): void
    {
        $mock = new MockHandler([
            new ConnectException('Connection refused to http://ha.local:8123 with Bearer ultra-secret-ha-token', new Request('GET', 'api/states/sensor.temp')),
        ]);
        $http = new Client(['handler' => HandlerStack::create($mock), 'http_errors' => false]);

        $tool = new HomeAssistantGetStateTool(
            'http://ha.local:8123',
            'ultra-secret-ha-token',
            new HomeAssistantPolicy(readEntities: ['sensor.temp']),
            $http,
        );

        $result = $tool->execute(['entity_id' => 'sensor.temp'], new ToolContext(userId: 1));

        self::assertSame(ToolResult::STATUS_ERROR, $result->status);
        self::assertSame('connection_failed', $result->output['error']);
        self::assertStringNotContainsString('ultra-secret-ha-token', $result->outputJson());
    }

    public function testLoadsHaAllowlistsFromEnvironmentVariablesWithoutOverridingHardBlocks(): void
    {
        $prevRead = getenv('HA_READ_ENTITIES');
        $prevWriteServices = getenv('HA_WRITE_SERVICES');
        $prevWriteEntities = getenv('HA_WRITE_ENTITIES');

        putenv('HA_READ_ENTITIES=sensor.*, weather.dom, lock.drzwi');
        putenv('HA_WRITE_SERVICES=light.turn_on, light.turn_off');
        putenv('HA_WRITE_ENTITIES=light.biurko, lock.drzwi');

        try {
            $builder = new \DI\ContainerBuilder();
            $settingsLoader = require dirname(__DIR__).'/src/settings.php';
            $settingsLoader($builder);
            $container = $builder->build();
            $ha = $container->get('settings')['ha'];

            self::assertContains('sensor.*', $ha['read_entities']);
            self::assertContains('weather.dom', $ha['read_entities']);
            self::assertContains('light.turn_on', $ha['write_services']);
            self::assertContains('light.biurko', $ha['write_entities']);

            $policy = new HomeAssistantPolicy(
                readEntities: $ha['read_entities'],
                writeServices: $ha['write_services'],
                writeEntities: $ha['write_entities'],
            );
            self::assertTrue($policy->checkRead('sensor.temp')['allowed']);
            self::assertFalse($policy->checkRead('lock.drzwi')['allowed'], 'Hard-blocked domain must stay blocked even if listed in env.');
            self::assertTrue($policy->checkWrite('light', 'turn_on', 'light.biurko')['allowed']);
            self::assertFalse($policy->checkWrite('lock', 'unlock', 'lock.drzwi')['allowed']);
        } finally {
            putenv($prevRead === false ? 'HA_READ_ENTITIES' : 'HA_READ_ENTITIES='.$prevRead);
            putenv($prevWriteServices === false ? 'HA_WRITE_SERVICES' : 'HA_WRITE_SERVICES='.$prevWriteServices);
            putenv($prevWriteEntities === false ? 'HA_WRITE_ENTITIES' : 'HA_WRITE_ENTITIES='.$prevWriteEntities);
        }
    }

    public function testCallServiceForwardsWhiteAndColorTempKelvinParameters(): void
    {
        $history = [];
        $mock = new MockHandler([
            new Response(200, ['Content-Type' => 'application/json'], '[]'),
        ]);
        $stack = HandlerStack::create($mock);
        $stack->push(Middleware::history($history));
        $http = new Client(['handler' => $stack, 'base_uri' => 'http://ha.local:8123/', 'http_errors' => false]);

        $policy = new HomeAssistantPolicy(
            writeServices: ['light.turn_on'],
            writeEntities: ['light.salon_lamp_lampka'],
        );
        $tool = new HomeAssistantCallServiceTool('http://ha.local:8123', 'ha-token', $policy, $http);

        $result = $tool->execute([
            'domain' => 'light',
            'service' => 'turn_on',
            'entity_id' => 'light.salon_lamp_lampka',
            'white' => 255,
            'color_temp_kelvin' => 4000,
        ], new ToolContext(userId: 1));

        self::assertSame(ToolResult::STATUS_OK, $result->status);
        self::assertCount(1, $history);
        $sent = json_decode((string) $history[0]['request']->getBody(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('light.salon_lamp_lampka', $sent['entity_id']);
        self::assertSame(255, $sent['white']);
        self::assertSame(4000, $sent['color_temp_kelvin']);
    }

    public function testCallServiceRejectsOutOfRangeLightParametersWithoutHttpRequest(): void
    {
        $history = [];
        $mock = new MockHandler([]);
        $stack = HandlerStack::create($mock);
        $stack->push(Middleware::history($history));
        $http = new Client(['handler' => $stack, 'base_uri' => 'http://ha.local:8123/', 'http_errors' => false]);

        $policy = new HomeAssistantPolicy(
            writeServices: ['light.turn_on'],
            writeEntities: ['light.salon_lamp_lampka'],
        );
        $tool = new HomeAssistantCallServiceTool('http://ha.local:8123', 'ha-token', $policy, $http);

        $badBrightness = $tool->execute(['domain' => 'light', 'service' => 'turn_on', 'entity_id' => 'light.salon_lamp_lampka', 'brightness_pct' => 101], new ToolContext(userId: 1));
        $badWhite = $tool->execute(['domain' => 'light', 'service' => 'turn_on', 'entity_id' => 'light.salon_lamp_lampka', 'white' => 300], new ToolContext(userId: 1));
        $badKelvinLow = $tool->execute(['domain' => 'light', 'service' => 'turn_on', 'entity_id' => 'light.salon_lamp_lampka', 'color_temp_kelvin' => 1999], new ToolContext(userId: 1));
        $badKelvinHigh = $tool->execute(['domain' => 'light', 'service' => 'turn_on', 'entity_id' => 'light.salon_lamp_lampka', 'color_temp_kelvin' => 6667], new ToolContext(userId: 1));

        self::assertSame(ToolResult::STATUS_ERROR, $badBrightness->status);
        self::assertSame('invalid_parameter', $badBrightness->output['error']);
        self::assertSame(ToolResult::STATUS_ERROR, $badWhite->status);
        self::assertSame('invalid_parameter', $badWhite->output['error']);
        self::assertSame(ToolResult::STATUS_ERROR, $badKelvinLow->status);
        self::assertSame('invalid_parameter', $badKelvinLow->output['error']);
        self::assertSame(ToolResult::STATUS_ERROR, $badKelvinHigh->status);
        self::assertSame('invalid_parameter', $badKelvinHigh->output['error']);
        self::assertCount(0, $history, 'No HTTP request must be sent when parameters are out of range.');
    }

    public function testAllowsExplicitSceneTurnOnAndRejectsOtherSceneSceneApplyWildcardsAndExtraParams(): void
    {
        $history = [];
        $mock = new MockHandler([
            new Response(200, ['Content-Type' => 'application/json'], '[]'),
        ]);
        $stack = HandlerStack::create($mock);
        $stack->push(Middleware::history($history));
        $http = new Client(['handler' => $stack, 'base_uri' => 'http://ha.local:8123/', 'http_errors' => false]);

        $policy = new HomeAssistantPolicy(
            writeServices: ['light.turn_on', 'light.turn_off', 'scene.turn_on', 'scene.apply', 'scene.create'],
            writeEntities: ['light.salon_lamp_lampka', 'light.zarowki', 'scene.nocne_tv', 'scene.salon_tv_off', 'scene.salon_tv_show'],
        );
        $tool = new HomeAssistantCallServiceTool('http://ha.local:8123', 'ha-token', $policy, $http);

        // 1. Dozwolona scena przechodzi bez dodatkowych parametrów
        $ok = $tool->execute(['domain' => 'scene', 'service' => 'turn_on', 'entity_id' => 'scene.nocne_tv'], new ToolContext(userId: 1));
        self::assertSame(ToolResult::STATUS_OK, $ok->status);
        self::assertCount(1, $history);
        $sent = json_decode((string) $history[0]['request']->getBody(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(['entity_id' => 'scene.nocne_tv'], $sent);

        // 2. Inna scena spoza listy jest odrzucana
        $otherScene = $tool->execute(['domain' => 'scene', 'service' => 'turn_on', 'entity_id' => 'scene.inna_scena'], new ToolContext(userId: 1));
        self::assertSame(ToolResult::STATUS_ERROR, $otherScene->status);
        self::assertSame('entity_not_in_allowlist', $otherScene->output['error']);

        // 3. scene.apply i scene.create są twardo blokowane nawet jeśli są na liście
        $apply = $tool->execute(['domain' => 'scene', 'service' => 'apply', 'entity_id' => 'scene.nocne_tv'], new ToolContext(userId: 1));
        $create = $tool->execute(['domain' => 'scene', 'service' => 'create', 'entity_id' => 'scene.nocne_tv'], new ToolContext(userId: 1));
        self::assertSame(ToolResult::STATUS_ERROR, $apply->status);
        self::assertSame('blocked_critical_domain', $apply->output['error']);
        self::assertSame(ToolResult::STATUS_ERROR, $create->status);
        self::assertSame('blocked_critical_domain', $create->output['error']);

        // 4. scene.turn_on odrzuca dodatkowe parametry światła
        $withParam = $tool->execute(['domain' => 'scene', 'service' => 'turn_on', 'entity_id' => 'scene.nocne_tv', 'brightness_pct' => 100], new ToolContext(userId: 1));
        self::assertSame(ToolResult::STATUS_ERROR, $withParam->status);
        self::assertSame('invalid_parameter', $withParam->output['error']);

        // 5. Wildcard scene.* na liście zapisu jest ignorowany
        $wildcardPolicy = new HomeAssistantPolicy(
            writeServices: ['scene.turn_on'],
            writeEntities: ['scene.*'],
        );
        self::assertFalse($wildcardPolicy->checkWrite('scene', 'turn_on', 'scene.nocne_tv')['allowed']);
        self::assertCount(1, $history, 'Only the single allowed scene call should have hit HTTP.');
    }
}
