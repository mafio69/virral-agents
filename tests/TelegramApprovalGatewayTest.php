<?php

declare(strict_types=1);

namespace Tests;

use App\Infrastructure\Approval\ApprovalGatewayInterface;
use App\Infrastructure\Approval\TelegramApprovalGateway;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;

final class TelegramApprovalGatewayTest extends TestCase
{
    public function testApprovesWhenOwnerChatIdClicksAllow(): void
    {
        $history = [];
        $mock = new MockHandler([
            // 1. drainPendingOffset
            new Response(200, [], json_encode(['ok' => true, 'result' => [['update_id' => 100]]], JSON_THROW_ON_ERROR)),
            // 2. sendMessage
            new Response(200, [], json_encode(['ok' => true, 'result' => ['message_id' => 55]], JSON_THROW_ON_ERROR)),
            // 3. getUpdates -> owner clicks Allow
            new Response(200, [], json_encode([
                'ok' => true,
                'result' => [
                    [
                        'update_id' => 101,
                        'callback_query' => [
                            'id' => 'cb_owner_1',
                            'from' => ['id' => 777001],
                            'message' => ['chat' => ['id' => 777001]],
                            'data' => 'agent_approve:42:allow',
                        ],
                    ],
                ],
            ], JSON_THROW_ON_ERROR)),
            // 4. answerCallbackQuery
            new Response(200, [], json_encode(['ok' => true, 'result' => true], JSON_THROW_ON_ERROR)),
        ]);

        $stack = HandlerStack::create($mock);
        $stack->push(Middleware::history($history));
        $http = new Client(['handler' => $stack, 'base_uri' => TelegramApprovalGateway::DEFAULT_BASE_URI, 'http_errors' => false]);

        $now = 1700000000;
        $gateway = new TelegramApprovalGateway(
            botToken: '12345:FAKE_BOT_TOKEN',
            ownerChatId: '777001',
            httpClient: $http,
            clock: static function () use (&$now): int {
                return $now;
            },
            sleeper: static function (): void {},
        );

        $decision = $gateway->requestDecision(
            approvalId: 42,
            toolName: 'todoist_add_task',
            risk: 'write',
            arguments: ['content' => 'Kupić kawę jutro', 'api_key' => 'secret-leak-test'],
            timeoutSeconds: 600,
        );

        self::assertSame(ApprovalGatewayInterface::DECISION_ALLOW, $decision);
        self::assertCount(4, $history);

        $sendBody = json_decode((string) $history[1]['request']->getBody(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('777001', $sendBody['chat_id']);
        self::assertStringContainsString('todoist_add_task', $sendBody['text']);
        self::assertStringContainsString('Kupić kawę jutro', $sendBody['text']);
        self::assertStringNotContainsString('secret-leak-test', $sendBody['text']);
        self::assertSame('agent_approve:42:allow', $sendBody['reply_markup']['inline_keyboard'][0][0]['callback_data']);
        self::assertSame('agent_approve:42:deny', $sendBody['reply_markup']['inline_keyboard'][0][1]['callback_data']);
    }

    public function testRejectsForeignChatIdAndAcceptsSubsequentOwnerDeny(): void
    {
        $history = [];
        $mock = new MockHandler([
            // 1. drainPendingOffset
            new Response(200, [], json_encode(['ok' => true, 'result' => []], JSON_THROW_ON_ERROR)),
            // 2. sendMessage
            new Response(200, [], json_encode(['ok' => true, 'result' => ['message_id' => 56]], JSON_THROW_ON_ERROR)),
            // 3. getUpdates -> attacker tries to Allow
            new Response(200, [], json_encode([
                'ok' => true,
                'result' => [
                    [
                        'update_id' => 201,
                        'callback_query' => [
                            'id' => 'cb_attacker',
                            'from' => ['id' => 999999],
                            'message' => ['chat' => ['id' => 999999]],
                            'data' => 'agent_approve:7:allow',
                        ],
                    ],
                ],
            ], JSON_THROW_ON_ERROR)),
            // 4. answerCallbackQuery (rejection alert to attacker)
            new Response(200, [], json_encode(['ok' => true, 'result' => true], JSON_THROW_ON_ERROR)),
            // 5. getUpdates -> real owner clicks Deny
            new Response(200, [], json_encode([
                'ok' => true,
                'result' => [
                    [
                        'update_id' => 202,
                        'callback_query' => [
                            'id' => 'cb_owner_deny',
                            'from' => ['id' => 777001],
                            'message' => ['chat' => ['id' => 777001]],
                            'data' => 'agent_approve:7:deny',
                        ],
                    ],
                ],
            ], JSON_THROW_ON_ERROR)),
            // 6. answerCallbackQuery (owner ack)
            new Response(200, [], json_encode(['ok' => true, 'result' => true], JSON_THROW_ON_ERROR)),
        ]);

        $stack = HandlerStack::create($mock);
        $stack->push(Middleware::history($history));
        $http = new Client(['handler' => $stack, 'base_uri' => TelegramApprovalGateway::DEFAULT_BASE_URI, 'http_errors' => false]);

        $now = 1700000000;
        $gateway = new TelegramApprovalGateway(
            botToken: '12345:FAKE_BOT_TOKEN',
            ownerChatId: '777001',
            httpClient: $http,
            clock: static function () use (&$now): int {
                return $now;
            },
            sleeper: static function () use (&$now): void {
                $now += 5;
            },
        );

        $decision = $gateway->requestDecision(7, 'todoist_add_task', 'write', ['content' => 'Test'], 600);

        self::assertSame(ApprovalGatewayInterface::DECISION_DENY, $decision);
        $attackerAck = json_decode((string) $history[3]['request']->getBody(), true, 512, JSON_THROW_ON_ERROR);
        self::assertTrue($attackerAck['show_alert']);
        self::assertStringContainsString('Brak uprawnień', $attackerAck['text']);
    }

    public function testAutomaticallyDeniesAfterTenMinuteTimeout(): void
    {
        $mock = new MockHandler([
            new Response(200, [], json_encode(['ok' => true, 'result' => []], JSON_THROW_ON_ERROR)),
            new Response(200, [], json_encode(['ok' => true, 'result' => ['message_id' => 57]], JSON_THROW_ON_ERROR)),
            new Response(200, [], json_encode(['ok' => true, 'result' => []], JSON_THROW_ON_ERROR)),
        ]);
        $http = new Client(['handler' => HandlerStack::create($mock), 'http_errors' => false]);

        $now = 1700000000;
        $gateway = new TelegramApprovalGateway(
            botToken: '12345:FAKE_BOT_TOKEN',
            ownerChatId: '777001',
            httpClient: $http,
            clock: static function () use (&$now): int {
                return $now;
            },
            sleeper: static function () use (&$now): void {
                // Simulate 10 minutes passing without a response.
                $now += 601;
            },
        );

        $decision = $gateway->requestDecision(9, 'todoist_add_task', 'write', ['content' => 'Timeout test'], 600);

        self::assertSame(ApprovalGatewayInterface::DECISION_DENY, $decision);
    }

    public function testDefaultsToDenyWhenNotConfigured(): void
    {
        $gateway = new TelegramApprovalGateway('', '');
        self::assertFalse($gateway->isConfigured());
        self::assertSame(
            ApprovalGatewayInterface::DECISION_DENY,
            $gateway->requestDecision(1, 'todoist_add_task', 'write', ['content' => 'Test'])
        );
    }
}
