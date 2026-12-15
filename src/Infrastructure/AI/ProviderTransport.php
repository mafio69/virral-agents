<?php

declare(strict_types=1);

namespace App\Infrastructure\AI;

use App\Exception\AiConnectionException;
use GuzzleHttp\Client;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\Exception\RequestException;

final readonly class ProviderTransport
{
    private const DEFAULT_TRANSIENT_RETRIES = 2;

    private ClientInterface $http;
    private int $maxTransientRetries;

    public function __construct(
        string $baseUri,
        #[\SensitiveParameter] private string $apiKey,
        private string $authHeader = 'Authorization',
        private string $authPrefix = 'Bearer ',
        private array $headers = [],
        ?ClientInterface $http = null,
        ?int $maxTransientRetries = null,
        private int $retryDelayMs = 1000,
    ) {
        $this->http = $http ?? new Client(['base_uri' => $baseUri, 'connect_timeout' => 10]);
        $this->maxTransientRetries = max(0, $maxTransientRetries ?? ($http === null ? self::DEFAULT_TRANSIENT_RETRIES : 0));
    }

    public function isConfigured(): bool
    {
        return trim($this->apiKey) !== '' && !str_starts_with($this->apiKey, 'encrypted:');
    }

    public function request(string $method, string $path, ?array $payload = null, array $query = [], int $maxResponseBytes = 4194304): array
    {
        if (!$this->isConfigured()) {
            throw new AiConnectionException('missing_configuration');
        }

        $response = null;
        for ($attempt = 0; $attempt <= $this->maxTransientRetries; $attempt++) {
            try {
                $response = $this->http->request($method, $path, [
                    'headers' => [...$this->headers, 'Accept' => 'application/json', $this->authHeader => $this->authPrefix.$this->apiKey],
                    'allow_redirects' => false,
                    'timeout' => $method === 'GET' ? 30 : 300,
                    'stream' => true,
                    'query' => $query,
                    ...($payload !== null ? ['json' => $payload] : []),
                ]);
            } catch (RequestException $error) {
                $status = $error->getResponse()?->getStatusCode() ?? 0;
                if ($this->isTransientStatus($status) && $attempt < $this->maxTransientRetries) {
                    $retryAfter = $error->getResponse()?->getHeaderLine('Retry-After');
                    $this->sleepBeforeRetry($attempt, $retryAfter !== '' ? $retryAfter : null);
                    continue;
                }
                $diagnostics = $status > 0 ? ['upstream_status' => $status] : [];
                throw new AiConnectionException($this->isTimeout($error->getHandlerContext()) ? 'provider_timeout' : $this->reason($status), $diagnostics);
            } catch (ConnectException $error) {
                if (!$this->isTimeout($error->getHandlerContext()) && $attempt < min(1, $this->maxTransientRetries)) {
                    $this->sleepBeforeRetry($attempt);
                    continue;
                }
                throw new AiConnectionException($this->isTimeout($error->getHandlerContext()) ? 'provider_timeout' : 'connection_failed');
            } catch (GuzzleException) {
                throw new AiConnectionException('connection_failed');
            }

            $status = $response->getStatusCode();
            if ($this->isTransientStatus($status) && $attempt < $this->maxTransientRetries) {
                $retryAfter = $response->getHeaderLine('Retry-After');
                $response->getBody()->close();
                $this->sleepBeforeRetry($attempt, $retryAfter !== '' ? $retryAfter : null);
                continue;
            }
            if ($status < 200 || $status >= 300) {
                $response->getBody()->close();
                throw new AiConnectionException($this->reason($status), ['upstream_status' => $status]);
            }
            break;
        }

        if ($response === null) {
            throw new AiConnectionException('connection_failed');
        }
        $stream = $response->getBody();
        try {
            $json = '';
            while (!$stream->eof() && strlen($json) <= $maxResponseBytes) {
                $json .= $stream->read(8192);
            }
            if (strlen($json) > $maxResponseBytes) {
                throw new AiConnectionException('invalid_response');
            }
            $body = json_decode($json, true, 128, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new AiConnectionException('invalid_response');
        } finally {
            $stream->close();
        }
        if (!is_array($body)) {
            throw new AiConnectionException('invalid_response');
        }
        return $body;
    }

    private function reason(int $status): string
    {
        return match ($status) {
            400 => 'provider_bad_request',
            401, 403 => 'provider_auth',
            404 => 'model_unavailable',
            402, 429 => 'provider_limit',
            408, 504 => 'provider_timeout',
            default => 'connection_failed',
        };
    }

    private function isTransientStatus(int $status): bool
    {
        return in_array($status, [429, 500, 502, 503, 504, 529], true);
    }

    private function sleepBeforeRetry(int $attempt, ?string $retryAfterHeader = null): void
    {
        if ($this->retryDelayMs <= 0) {
            return;
        }
        $delayMs = min(5000, $this->retryDelayMs * (2 ** $attempt));
        if ($retryAfterHeader !== null && preg_match('/^\d+$/', trim($retryAfterHeader)) === 1) {
            $headerMs = ((int) trim($retryAfterHeader)) * 1000;
            if ($headerMs > 0) {
                $delayMs = min(5000, $headerMs);
            }
        }
        $jitterMs = random_int(0, 250);
        usleep(($delayMs + $jitterMs) * 1000);
    }

    private function isTimeout(array $handlerContext): bool
    {
        // cURL error 28: operation timed out.
        return ($handlerContext['errno'] ?? null) === 28;
    }
}
