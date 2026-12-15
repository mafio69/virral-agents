<?php

declare(strict_types=1);

namespace Tests;

use App\Dto\AI\AiModel;
use App\Exception\AiConnectionException;
use App\Infrastructure\AI\AnthropicProvider;
use App\Infrastructure\AI\ChatModelRegistryInterface;
use App\Infrastructure\AI\ChatProviderInterface;
use App\Infrastructure\AI\OpenAiProvider;
use App\Infrastructure\AI\ProviderRegistry;
use App\Infrastructure\AI\ProviderTransport;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;

final class TransportAndCatalogueResilienceTest extends TestCase
{
    public function testTransportRetries429And529AndConnectExceptionAndReportsBadRequestDiagnostics(): void
    {
        $mock = new MockHandler([
            new Response(429, ['Retry-After' => '1']),
            new Response(529),
            new Response(200, ['Content-Type' => 'application/json'], '{"ok":true}'),
        ]);
        $transport = new ProviderTransport(
            'https://example.test/',
            'secret',
            http: new Client(['handler' => HandlerStack::create($mock)]),
            maxTransientRetries: 2,
            retryDelayMs: 0,
        );
        $this->assertSame(['ok' => true], $transport->request('POST', 'test', ['a' => 1]));

        $connectMock = new MockHandler([
            new ConnectException('TLS reset', new Request('POST', 'test')),
            new Response(200, ['Content-Type' => 'application/json'], '{"recovered":true}'),
        ]);
        $connectTransport = new ProviderTransport(
            'https://example.test/',
            'secret',
            http: new Client(['handler' => HandlerStack::create($connectMock)]),
            maxTransientRetries: 1,
            retryDelayMs: 0,
        );
        $this->assertSame(['recovered' => true], $connectTransport->request('POST', 'test', ['a' => 1]));

        $badReqMock = new MockHandler([
            new Response(400, ['Content-Type' => 'application/json'], '{"error":"bad"}'),
        ]);
        $badReqTransport = new ProviderTransport(
            'https://example.test/',
            'secret',
            http: new Client(['handler' => HandlerStack::create($badReqMock)]),
            maxTransientRetries: 0,
            retryDelayMs: 0,
        );
        try {
            $badReqTransport->request('POST', 'test', ['a' => 1]);
            $this->fail('Expected provider_bad_request');
        } catch (AiConnectionException $e) {
            $this->assertSame('provider_bad_request', $e->reason);
            $this->assertSame(['upstream_status' => 400], $e->diagnostics);
        }
    }

    public function testOpenAiAndAnthropicSkipUnusualModelIdsWithoutPoisonPillFailure(): void
    {
        $openAiMock = new MockHandler([
            new Response(200, ['Content-Type' => 'application/json'], json_encode([
                'data' => [
                    ['id' => 'ft:gpt-4o:org:custom:123'],
                    ['id' => 'gpt-5'],
                ],
            ], JSON_THROW_ON_ERROR)),
        ]);
        $openAi = new OpenAiProvider(new ProviderTransport('https://example.test/', 'k', http: new Client(['handler' => HandlerStack::create($openAiMock)])));
        $openAiModels = $openAi->listModels();
        $this->assertCount(1, $openAiModels);
        $this->assertSame('gpt-5', $openAiModels[0]['id']);

        $anthropicMock = new MockHandler([
            new Response(200, ['Content-Type' => 'application/json'], json_encode([
                'data' => [
                    ['id' => 'experimental-non-claude-1', 'display_name' => 'Exp'],
                    ['id' => 'claude-sonnet-4-5', 'display_name' => 'Claude Sonnet 4.5'],
                ],
                'has_more' => false,
            ], JSON_THROW_ON_ERROR)),
        ]);
        $anthropic = new AnthropicProvider(new ProviderTransport('https://example.test/', 'k', http: new Client(['handler' => HandlerStack::create($anthropicMock)])));
        $anthropicModels = $anthropic->listModels();
        $this->assertCount(1, $anthropicModels);
        $this->assertSame('claude-sonnet-4-5', $anthropicModels[0]['id']);
    }

    public function testProviderRegistryCachesModelsOnDiskWithStaleFallback(): void
    {
        $cacheDir = sys_get_temp_dir().'/virral-cache-test-'.bin2hex(random_bytes(5));
        $calls = 0;
        $shouldFail = false;

        $provider = new class ($calls, $shouldFail) implements ChatProviderInterface {
            public function __construct(private int &$calls, private bool &$shouldFail)
            {
            }

            public function id(): string
            {
                return 'demo';
            }

            public function name(): string
            {
                return 'Demo';
            }

            public function isConfigured(): bool
            {
                return true;
            }

            public function listModels(): array
            {
                $this->calls++;
                if ($this->shouldFail) {
                    throw new AiConnectionException('connection_failed');
                }
                return [['id' => 'demo-1', 'name' => 'Demo 1', 'supports_images' => false]];
            }

            public function generate(array $messages, ?string $model = null): string
            {
                return '';
            }
        };

        $legacy = new class () implements ChatModelRegistryInterface {
            public function listModels(): array
            {
                return [];
            }

            public function resolve(string $selector): AiModel
            {
                throw new AiConnectionException('model_unavailable');
            }

            public function clientFor(AiModel $model): \App\Infrastructure\AI\AiClientInterface
            {
                throw new AiConnectionException('missing_configuration');
            }
        };

        try {
            $registry1 = new ProviderRegistry($legacy, ['demo' => $provider], cacheDir: $cacheDir, cacheTtlSeconds: 1800);
            $this->assertSame('demo-1', $registry1->resolve('demo:demo-1')->idModel);
            $this->assertSame(1, $calls);

            // Second instance reads from fresh disk cache without hitting upstream API.
            $registry2 = new ProviderRegistry($legacy, ['demo' => $provider], cacheDir: $cacheDir, cacheTtlSeconds: 1800);
            $this->assertSame('demo-1', $registry2->resolve('demo:demo-1')->idModel);
            $this->assertSame(1, $calls);

            // Expired cache with upstream failure falls back to stale cache instead of failing chat.
            $shouldFail = true;
            $registry3 = new ProviderRegistry($legacy, ['demo' => $provider], cacheDir: $cacheDir, cacheTtlSeconds: 0);
            $this->assertSame('demo-1', $registry3->resolve('demo:demo-1')->idModel);
            $this->assertSame(2, $calls);
        } finally {
            foreach (glob($cacheDir.'/*') ?: [] as $file) {
                @unlink($file);
            }
            @rmdir($cacheDir);
        }
    }
}
