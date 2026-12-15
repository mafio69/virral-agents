<?php

declare(strict_types=1);

namespace Tests;

use App\Dto\Agent\ToolCall;
use App\Dto\Agent\ToolContext;
use App\Dto\Agent\ToolResult;
use App\Dto\Agent\ToolRisk;
use App\Exception\AiConnectionException;
use App\Infrastructure\AI\AnthropicProvider;
use App\Infrastructure\AI\GeminiProvider;
use App\Infrastructure\AI\MessageRoleNormalizer;
use App\Infrastructure\AI\OpenAiProvider;
use App\Infrastructure\AI\ProviderTransport;
use App\Infrastructure\Tools\AgentToolInterface;
use App\Infrastructure\Tools\ToolRegistry;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;

final class ProviderProtocolFixesTest extends TestCase
{
    private function dummyRegistry(): ToolRegistry
    {
        $tool = new class () implements AgentToolInterface {
            public function name(): string
            {
                return 'dummy_read';
            }

            public function description(): string
            {
                return 'Dummy read tool';
            }

            public function risk(): ToolRisk
            {
                return ToolRisk::Read;
            }

            public function schema(): array
            {
                return [
                    'type' => 'object',
                    'properties' => ['q' => ['type' => 'string']],
                    'required' => [],
                    'additionalProperties' => false,
                ];
            }

            public function producesUntrustedData(): bool
            {
                return false;
            }

            public function execute(array $arguments, ToolContext $context): ToolResult
            {
                return new ToolResult('', 'dummy_read', ['ok' => true]);
            }
        };

        return new ToolRegistry([$tool]);
    }

    public function testMessageRoleNormalizerMergesConsecutiveUsersWithoutTouchingToolRoles(): void
    {
        $call = new ToolCall('c1', 'dummy_read', []);
        $result = new ToolResult('c1', 'dummy_read', ['v' => 1]);
        $normalized = MessageRoleNormalizer::normalize([
            ['role' => 'user', 'content' => 'Pierwsze pytanie'],
            ['role' => 'user', 'content' => 'Drugie pytanie'],
            ['role' => 'assistant_tool_call', 'call' => $call],
            ['role' => 'tool_result', 'result' => $result],
            ['role' => 'user', 'content' => 'Synteza'],
        ]);

        $this->assertCount(4, $normalized);
        $this->assertSame("Pierwsze pytanie\n\nDrugie pytanie", $normalized[0]['content']);
        $this->assertSame('assistant_tool_call', $normalized[1]['role']);
        $this->assertSame('tool_result', $normalized[2]['role']);
        $this->assertSame('Synteza', $normalized[3]['content']);
    }

    public function testOpenAiPreservesReasoningItemsAcrossToolTurnsAndMapsIncompleteToOutputLimit(): void
    {
        $history = [];
        $mock = new MockHandler([
            new Response(200, ['Content-Type' => 'application/json'], json_encode([
                'output' => [
                    ['type' => 'reasoning', 'id' => 'rs_1', 'encrypted_content' => 'enc_abc'],
                    ['type' => 'function_call', 'call_id' => 'call_1', 'name' => 'dummy_read', 'arguments' => '{}'],
                ],
                'usage' => ['input_tokens' => 10, 'output_tokens' => 5],
            ], JSON_THROW_ON_ERROR)),
            new Response(200, ['Content-Type' => 'application/json'], json_encode([
                'status' => 'incomplete',
                'incomplete_details' => ['reason' => 'max_output_tokens'],
                'output' => [],
            ], JSON_THROW_ON_ERROR)),
        ]);
        $stack = HandlerStack::create($mock);
        $stack->push(Middleware::history($history));
        $provider = new OpenAiProvider(new ProviderTransport('https://example.test/', 'test-key', http: new Client(['handler' => $stack])));
        $registry = $this->dummyRegistry();

        $turn1 = $provider->generateWithToolCalls([
            ['role' => 'user', 'content' => 'Sprawdź dane'],
        ], $registry, 'gpt-5');

        $this->assertNotNull($turn1->toolCall);
        $this->assertCount(1, $turn1->toolCall->metadata['reasoning_items'] ?? []);

        $firstPayload = json_decode((string) $history[0]['request']->getBody(), true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame(['reasoning.encrypted_content'], $firstPayload['include']);

        try {
            $provider->generateWithToolCalls([
                ['role' => 'user', 'content' => 'Sprawdź dane'],
                ['role' => 'assistant_tool_call', 'call' => $turn1->toolCall],
                ['role' => 'tool_result', 'result' => new ToolResult('call_1', 'dummy_read', ['ok' => true])],
            ], $registry, 'gpt-5');
            $this->fail('Expected output_limit exception');
        } catch (AiConnectionException $e) {
            $this->assertSame('output_limit', $e->reason);
        }

        $secondPayload = json_decode((string) $history[1]['request']->getBody(), true, 512, JSON_THROW_ON_ERROR);
        $types = array_column($secondPayload['input'], 'type');
        $this->assertContains('reasoning', $types);
        $this->assertContains('function_call', $types);
    }

    public function testGeminiPreservesThoughtPartsAndSignatureAcrossToolTurnsAndMapsSafetyBlock(): void
    {
        $history = [];
        $mock = new MockHandler([
            new Response(200, ['Content-Type' => 'application/json'], json_encode([
                'candidates' => [[
                    'finishReason' => 'STOP',
                    'content' => [
                        'parts' => [
                            ['thought' => true, 'text' => 'Analizuję...', 'thoughtSignature' => 'sig_from_thought'],
                            ['functionCall' => ['id' => 'g_1', 'name' => 'dummy_read', 'args' => new \stdClass()]],
                        ],
                    ],
                ]],
            ], JSON_THROW_ON_ERROR)),
            new Response(200, ['Content-Type' => 'application/json'], json_encode([
                'candidates' => [[
                    'finishReason' => 'SAFETY',
                    'content' => ['parts' => []],
                ]],
            ], JSON_THROW_ON_ERROR)),
        ]);
        $stack = HandlerStack::create($mock);
        $stack->push(Middleware::history($history));
        $provider = new GeminiProvider(new ProviderTransport('https://example.test/', 'test-key', http: new Client(['handler' => $stack])));
        $registry = $this->dummyRegistry();

        $turn1 = $provider->generateWithToolCalls([
            ['role' => 'user', 'content' => 'Sprawdź'],
        ], $registry, 'gemini-2.5-pro');

        $this->assertNotNull($turn1->toolCall);
        $this->assertSame('sig_from_thought', $turn1->toolCall->metadata['thought_signature'] ?? null);
        $this->assertCount(1, $turn1->toolCall->metadata['thought_parts'] ?? []);

        try {
            $provider->generateWithToolCalls([
                ['role' => 'user', 'content' => 'Sprawdź'],
                ['role' => 'assistant_tool_call', 'call' => $turn1->toolCall],
                ['role' => 'tool_result', 'result' => new ToolResult('g_1', 'dummy_read', ['ok' => true])],
            ], $registry, 'gemini-2.5-pro');
            $this->fail('Expected content_blocked exception');
        } catch (AiConnectionException $e) {
            $this->assertSame('content_blocked', $e->reason);
        }

        $secondPayload = json_decode((string) $history[1]['request']->getBody(), true, 512, JSON_THROW_ON_ERROR);
        $modelTurn = $secondPayload['contents'][1] ?? [];
        $this->assertSame('model', $modelTurn['role'] ?? null);
        $this->assertTrue(($modelTurn['parts'][0]['thought'] ?? false) === true);
        $this->assertSame('sig_from_thought', $modelTurn['parts'][1]['thoughtSignature'] ?? null);
    }

    public function testAnthropicMergesToolResultAndSynthesisUserPromptIntoSingleUserTurn(): void
    {
        $history = [];
        $mock = new MockHandler([
            new Response(200, ['Content-Type' => 'application/json'], json_encode([
                'content' => [['type' => 'text', 'text' => 'Gotowa synteza']],
                'usage' => ['input_tokens' => 20, 'output_tokens' => 10],
            ], JSON_THROW_ON_ERROR)),
        ]);
        $stack = HandlerStack::create($mock);
        $stack->push(Middleware::history($history));
        $provider = new AnthropicProvider(new ProviderTransport('https://example.test/', 'test-key', http: new Client(['handler' => $stack])));

        $reply = $provider->generateWithToolCalls([
            ['role' => 'user', 'content' => 'Pytanie 1'],
            ['role' => 'user', 'content' => 'Pytanie 2'],
            ['role' => 'assistant_tool_call', 'call' => new ToolCall('tu_1', 'dummy_read', [])],
            ['role' => 'tool_result', 'result' => new ToolResult('tu_1', 'dummy_read', ['ok' => true])],
            ['role' => 'user', 'content' => 'Podsumuj na podstawie danych.'],
        ], new ToolRegistry([]), 'claude-sonnet-4-5');

        $this->assertSame('Gotowa synteza', $reply->text);
        $payload = json_decode((string) $history[0]['request']->getBody(), true, 512, JSON_THROW_ON_ERROR);
        $roles = array_column($payload['messages'], 'role');
        $this->assertSame(['user', 'assistant', 'user'], $roles);
        $this->assertCount(2, $payload['messages'][2]['content']);
        $this->assertSame('tool_result', $payload['messages'][2]['content'][0]['type']);
        $this->assertSame('text', $payload['messages'][2]['content'][1]['type']);
    }
}
