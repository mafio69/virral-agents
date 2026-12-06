<?php

declare(strict_types=1);

namespace Tests;

use App\Dto\Agent\AgentModelReply;
use App\Dto\Agent\ToolCall;
use App\Dto\Agent\ToolContext;
use App\Dto\Agent\ToolResult;
use App\Infrastructure\AI\AgentToolClientInterface;
use App\Infrastructure\AI\AnthropicProvider;
use App\Infrastructure\AI\GeminiProvider;
use App\Infrastructure\AI\OpenAiProvider;
use App\Infrastructure\AI\ProviderTransport;
use App\Infrastructure\Tools\TodoistFindTasksTool;
use App\Infrastructure\Tools\ToolRegistry;
use App\Infrastructure\Tools\WebSearchTool;
use App\Repository\ChatUsageRepository;
use App\Service\AgentRunner;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use PDO;
use PHPUnit\Framework\TestCase;

final class AgentRunnerTest extends TestCase
{
    public function testRunsTodoistReadLoopAndReturnsToolChipAndUsage(): void
    {
        $todoistMock = new MockHandler([
            new Response(200, [], json_encode([
                ['id' => '1', 'content' => 'Zadzwonić do kuriera', 'priority' => 2, 'due' => ['date' => '2026-12-06']],
            ], JSON_THROW_ON_ERROR)),
        ]);
        $todoist = new TodoistFindTasksTool('tok', new Client(['handler' => HandlerStack::create($todoistMock), 'http_errors' => false]));
        $registry = new ToolRegistry([new WebSearchTool(), $todoist]);

        $client = new class () implements AgentToolClientInterface {
            public int $calls = 0;
            /** @var list<array<string, mixed>> */
            public array $lastMessages = [];
            /** @var list<string> */
            public array $exposedToolNames = [];

            public function generate(array $messages, ?string $model = null): string
            {
                return '';
            }

            public function isConfigured(): bool
            {
                return true;
            }

            public function generateWithToolCalls(array $messages, ToolRegistry $tools, string $model): AgentModelReply
            {
                $this->calls++;
                $this->lastMessages = $messages;
                $this->exposedToolNames = array_map(static fn (array $d): string => $d['name'], $tools->definitions());

                if ($this->calls === 1) {
                    return new AgentModelReply(
                        toolCall: new ToolCall('call_1', TodoistFindTasksTool::NAME, ['filter' => 'today']),
                        usage: ['prompt_tokens' => 100, 'completion_tokens' => 25],
                    );
                }

                return new AgentModelReply(
                    text: 'Na dziś masz 1 zadanie: Zadzwonić do kuriera.',
                    usage: ['prompt_tokens' => 180, 'completion_tokens' => 40],
                );
            }
        };

        $runner = new AgentRunner($registry, maxIterations: 6, dailyTokenBudget: 150000);
        $reply = $runner->runReadLoop($client, [['role' => 'user', 'content' => 'Jakie mam zadania na dziś?']], 'test-model', new ToolContext(1, 5));

        self::assertSame(2, $client->calls);
        // ExternalRead (web_search) must NOT be exposed in the automatic Read loop.
        self::assertSame([TodoistFindTasksTool::NAME], $client->exposedToolNames);
        self::assertSame('Na dziś masz 1 zadanie: Zadzwonić do kuriera.', $reply->text);
        self::assertSame([['name' => TodoistFindTasksTool::NAME, 'status' => ToolResult::STATUS_OK]], $reply->tools);
        self::assertSame(['prompt_tokens' => 280, 'completion_tokens' => 65], $reply->usage);
    }

    public function testStopsWhenMaxIterationsReached(): void
    {
        $todoistMock = new MockHandler([
            new Response(200, [], '[]'),
            new Response(200, [], '[]'),
        ]);
        $todoist = new TodoistFindTasksTool('tok', new Client(['handler' => HandlerStack::create($todoistMock), 'http_errors' => false]));
        $registry = new ToolRegistry([$todoist]);

        $client = new class () implements AgentToolClientInterface {
            public int $calls = 0;

            public function generate(array $messages, ?string $model = null): string
            {
                return '';
            }

            public function isConfigured(): bool
            {
                return true;
            }

            public function generateWithToolCalls(array $messages, ToolRegistry $tools, string $model): AgentModelReply
            {
                $this->calls++;
                return new AgentModelReply(
                    toolCall: new ToolCall('call_'.$this->calls, TodoistFindTasksTool::NAME, []),
                    usage: ['prompt_tokens' => 10, 'completion_tokens' => 5],
                );
            }
        };

        $runner = new AgentRunner($registry, maxIterations: 2, dailyTokenBudget: 150000);
        $reply = $runner->runReadLoop($client, [['role' => 'user', 'content' => 'Zadania']], 'test-model', new ToolContext(1));

        self::assertSame(2, $client->calls);
        self::assertStringContainsString('maksymalną liczbę iteracji', $reply->text);
        self::assertCount(2, $reply->tools);
    }

    public function testStopsWhenDailyTokenBudgetExceededInSqlite(): void
    {
        $pdo = new PDO('sqlite::memory:');
        $pdo->exec('CREATE TABLE chat_usage (message_id INTEGER PRIMARY KEY, model TEXT, prompt_tokens INTEGER, completion_tokens INTEGER, created_at TEXT)');
        $repo = new ChatUsageRepository($pdo);
        $repo->save(1, 'gpt-4o', 120000, 30000);

        $registry = new ToolRegistry([new TodoistFindTasksTool('tok')]);
        $client = new class () implements AgentToolClientInterface {
            public int $calls = 0;

            public function generate(array $messages, ?string $model = null): string
            {
                return '';
            }

            public function isConfigured(): bool
            {
                return true;
            }

            public function generateWithToolCalls(array $messages, ToolRegistry $tools, string $model): AgentModelReply
            {
                $this->calls++;
                return new AgentModelReply(text: 'Nie powinno się wykonać');
            }
        };

        $runner = new AgentRunner($registry, maxIterations: 6, dailyTokenBudget: 150000, usageRepository: $repo);
        $reply = $runner->runReadLoop($client, [['role' => 'user', 'content' => 'Zadania']], 'gpt-4o', new ToolContext(1));

        self::assertSame(0, $client->calls);
        self::assertStringContainsString('dzienny limit budżetu tokenów', $reply->text);
    }

    public function testProvidersTranslateNeutralToolCallsAndResults(): void
    {
        $registry = new ToolRegistry([new TodoistFindTasksTool('tok')]);
        $historyMessages = [
            ['role' => 'user', 'content' => 'Pokaż zadania'],
            ['role' => 'assistant_tool_call', 'call' => new ToolCall('tc_1', TodoistFindTasksTool::NAME, ['filter' => 'today'])],
            ['role' => 'tool_result', 'result' => new ToolResult('tc_1', TodoistFindTasksTool::NAME, ['count' => 0, 'tasks' => []])],
        ];

        // Anthropic
        $anthropicHistory = [];
        $anthropicStack = HandlerStack::create(new MockHandler([
            new Response(200, [], json_encode([
                'content' => [['type' => 'text', 'text' => 'Brak zadań.']],
                'usage' => ['input_tokens' => 40, 'output_tokens' => 10],
            ], JSON_THROW_ON_ERROR)),
        ]));
        $anthropicStack->push(Middleware::history($anthropicHistory));
        $anthropic = new AnthropicProvider(new ProviderTransport('https://api.anthropic.com/v1/', 'k', http: new Client(['handler' => $anthropicStack])));
        $aReply = $anthropic->generateWithToolCalls($historyMessages, $registry, 'claude-sonnet-4-5');
        self::assertSame('Brak zadań.', $aReply->text);
        $aBody = json_decode((string) $anthropicHistory[0]['request']->getBody(), true, 32, JSON_THROW_ON_ERROR);
        self::assertSame('tool_use', $aBody['messages'][1]['content'][0]['type']);
        self::assertSame('tool_result', $aBody['messages'][2]['content'][0]['type']);

        // OpenAI Responses
        $openaiHistory = [];
        $openaiStack = HandlerStack::create(new MockHandler([
            new Response(200, [], json_encode([
                'output' => [['type' => 'message', 'content' => [['type' => 'output_text', 'text' => 'Brak zadań (OpenAI).']]]],
                'usage' => ['input_tokens' => 50, 'output_tokens' => 12],
            ], JSON_THROW_ON_ERROR)),
        ]));
        $openaiStack->push(Middleware::history($openaiHistory));
        $openai = new OpenAiProvider(new ProviderTransport('https://api.openai.com/v1/', 'k', http: new Client(['handler' => $openaiStack])));
        $oReply = $openai->generateWithToolCalls($historyMessages, $registry, 'gpt-4o');
        self::assertSame('Brak zadań (OpenAI).', $oReply->text);
        $oBody = json_decode((string) $openaiHistory[0]['request']->getBody(), true, 32, JSON_THROW_ON_ERROR);
        self::assertSame('function_call', $oBody['input'][1]['type']);
        self::assertSame('function_call_output', $oBody['input'][2]['type']);

        // Gemini
        $geminiHistory = [];
        $geminiStack = HandlerStack::create(new MockHandler([
            new Response(200, [], json_encode([
                'candidates' => [['finishReason' => 'STOP', 'content' => ['parts' => [['text' => 'Brak zadań (Gemini).']]]]],
                'usageMetadata' => ['promptTokenCount' => 30, 'candidatesTokenCount' => 8],
            ], JSON_THROW_ON_ERROR)),
        ]));
        $geminiStack->push(Middleware::history($geminiHistory));
        $gemini = new GeminiProvider(new ProviderTransport('https://generativelanguage.googleapis.com/v1beta/', 'k', http: new Client(['handler' => $geminiStack])));
        $gReply = $gemini->generateWithToolCalls($historyMessages, $registry, 'gemini-2.5-flash');
        self::assertSame('Brak zadań (Gemini).', $gReply->text);
        $gBody = json_decode((string) $geminiHistory[0]['request']->getBody(), true, 32, JSON_THROW_ON_ERROR);
        self::assertArrayHasKey('functionCall', $gBody['contents'][1]['parts'][0]);
        self::assertArrayHasKey('functionResponse', $gBody['contents'][2]['parts'][0]);
    }
}
