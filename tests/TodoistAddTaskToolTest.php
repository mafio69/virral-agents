<?php

declare(strict_types=1);

namespace Tests;

use App\Dto\Agent\ToolContext;
use App\Dto\Agent\ToolResult;
use App\Dto\Agent\ToolRisk;
use App\Infrastructure\Tools\TodoistAddTaskTool;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;

final class TodoistAddTaskToolTest extends TestCase
{
    public function testCreatesTaskWithPostPayloadAndAuthorizationHeader(): void
    {
        $history = [];
        $mock = new MockHandler([
            new Response(200, ['Content-Type' => 'application/json'], json_encode([
                'id' => '9981',
                'content' => 'Kupić kawę jutro',
                'priority' => 3,
                'due' => ['date' => '2026-12-09', 'string' => 'jutro'],
                'url' => 'https://app.todoist.com/app/task/9981',
            ], JSON_THROW_ON_ERROR)),
        ]);
        $stack = HandlerStack::create($mock);
        $stack->push(Middleware::history($history));
        $client = new Client(['handler' => $stack, 'base_uri' => TodoistAddTaskTool::DEFAULT_BASE_URI, 'http_errors' => false]);

        $tool = new TodoistAddTaskTool('secret-todoist-token', $client);

        self::assertSame(ToolRisk::Write, $tool->risk());
        self::assertFalse($tool->producesUntrustedData());

        $result = $tool->execute([
            'content' => 'Kupić kawę jutro',
            'due_string' => 'jutro',
            'priority' => 3,
        ], new ToolContext(userId: 1));

        self::assertSame(ToolResult::STATUS_OK, $result->status);
        self::assertTrue($result->output['created']);
        self::assertSame('9981', $result->output['id']);
        self::assertSame('Kupić kawę jutro', $result->output['content']);
        self::assertSame('2026-12-09', $result->output['due']);
        self::assertSame('POST', $history[0]['request']->getMethod());
        self::assertSame('Bearer secret-todoist-token', $history[0]['request']->getHeaderLine('Authorization'));

        $sentBody = json_decode((string) $history[0]['request']->getBody(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('Kupić kawę jutro', $sentBody['content']);
        self::assertSame('jutro', $sentBody['due_string']);
        self::assertSame(3, $sentBody['priority']);
    }

    public function testReturnsSafeErrorWithoutLeakingTokenOnUnauthorized(): void
    {
        $mock = new MockHandler([
            new Response(401, [], 'Unauthorized'),
        ]);
        $client = new Client(['handler' => HandlerStack::create($mock), 'http_errors' => false]);
        $tool = new TodoistAddTaskTool('very-secret-key', $client);

        $result = $tool->execute(['content' => 'Test'], new ToolContext(userId: 1));

        self::assertSame(ToolResult::STATUS_ERROR, $result->status);
        self::assertSame('unauthorized', $result->output['error']);
        self::assertStringNotContainsString('very-secret-key', $result->outputJson());
    }

    public function testReturnsMissingConfigurationWhenKeyIsEmpty(): void
    {
        $tool = new TodoistAddTaskTool('');
        self::assertFalse($tool->isConfigured());

        $result = $tool->execute(['content' => 'Test'], new ToolContext(userId: 1));
        self::assertSame(ToolResult::STATUS_ERROR, $result->status);
        self::assertSame('missing_configuration', $result->output['error']);
    }
}
