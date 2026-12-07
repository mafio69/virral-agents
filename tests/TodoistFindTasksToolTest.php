<?php

declare(strict_types=1);

namespace Tests;

use App\Dto\Agent\ToolContext;
use App\Dto\Agent\ToolResult;
use App\Dto\Agent\ToolRisk;
use App\Infrastructure\Tools\TodoistFindTasksTool;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;

final class TodoistFindTasksToolTest extends TestCase
{
    public function testFetchesTasksWithFilterAndAuthorizationHeader(): void
    {
        $history = [];
        $mock = new MockHandler([
            new Response(200, ['Content-Type' => 'application/json'], json_encode([
                'results' => [
                    [
                        'id' => '101',
                        'content' => 'Kupić kawę',
                        'description' => 'Ziarnistą',
                        'priority' => 3,
                        'due' => ['date' => '2026-12-06'],
                        'labels' => ['dom'],
                    ],
                ],
            ], JSON_THROW_ON_ERROR)),
        ]);
        $stack = HandlerStack::create($mock);
        $stack->push(Middleware::history($history));
        $client = new Client(['handler' => $stack, 'base_uri' => TodoistFindTasksTool::DEFAULT_BASE_URI, 'http_errors' => false]);

        $tool = new TodoistFindTasksTool('secret-todoist-token', $client);

        self::assertSame(ToolRisk::Read, $tool->risk());
        self::assertFalse($tool->producesUntrustedData());

        $result = $tool->execute(['filter' => 'today', 'limit' => 10], new ToolContext(userId: 1));

        self::assertSame(ToolResult::STATUS_OK, $result->status);
        self::assertSame(1, $result->output['count']);
        self::assertSame('Kupić kawę', $result->output['tasks'][0]['content']);
        self::assertSame('Bearer secret-todoist-token', $history[0]['request']->getHeaderLine('Authorization'));
        self::assertStringContainsString('filter=today', (string) $history[0]['request']->getUri());
    }

    public function testReturnsSafeErrorWithoutLeakingTokenOnUnauthorized(): void
    {
        $mock = new MockHandler([
            new Response(401, [], 'Unauthorized: invalid token'),
        ]);
        $client = new Client(['handler' => HandlerStack::create($mock), 'http_errors' => false]);
        $tool = new TodoistFindTasksTool('super-secret-value', $client);

        $result = $tool->execute([], new ToolContext(userId: 1));

        self::assertSame(ToolResult::STATUS_ERROR, $result->status);
        self::assertSame('unauthorized', $result->output['error']);
        self::assertStringNotContainsString('super-secret-value', $result->outputJson());
    }

    public function testReturnsMissingConfigurationWhenKeyIsEmpty(): void
    {
        $tool = new TodoistFindTasksTool('');
        self::assertFalse($tool->isConfigured());

        $result = $tool->execute([], new ToolContext(userId: 1));
        self::assertSame(ToolResult::STATUS_ERROR, $result->status);
        self::assertSame('missing_configuration', $result->output['error']);
    }
}
