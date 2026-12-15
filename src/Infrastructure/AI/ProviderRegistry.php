<?php

declare(strict_types=1);

namespace App\Infrastructure\AI;

use App\Dto\AI\AiModel;
use App\Exception\AiConnectionException;

final readonly class ProviderRegistry implements MultiProviderRegistryInterface
{
    public const DEFAULT_CACHE_TTL_SECONDS = 1800;

    /** @param array<string, ChatProviderInterface> $providers */
    public function __construct(
        private ChatModelRegistryInterface $legacy,
        private array $providers,
        private ?string $cacheDir = null,
        private int $cacheTtlSeconds = self::DEFAULT_CACHE_TTL_SECONDS,
    ) {
    }

    public function connections(): array
    {
        // Connections without a usable key are hidden; existing chats still resolve them by selector.
        $configured = array_filter($this->providers, static fn (ChatProviderInterface $provider): bool => $provider->isConfigured());
        return array_map(static fn (ChatProviderInterface $provider): array => ['id' => $provider->id(), 'name' => $provider->name()], array_values($configured));
    }

    public function hasConnection(string $connection): bool
    {
        return isset($this->providers[$connection]);
    }

    public function listModels(): array
    {
        return $this->legacy->listModels();
    }

    public function listFor(string $connection): array
    {
        if ($connection === 'zai') {
            return $this->legacy->listModels();
        }
        $provider = $this->providers[$connection] ?? throw new AiConnectionException('model_unavailable');
        return array_map(static fn (array $model): array => [
            'id' => $connection.':'.$model['id'], 'name' => $provider->name().' — '.($model['name'] ?? $model['id']),
            'provider' => $connection, 'configured' => true, 'account_access_verified' => false,
            'supports_images' => $model['supports_images'] ?? false, 'is_default' => false,
            'generates_images' => $model['generates_images'] ?? false,
            'description' => 'Katalog dostawcy; dostęp do modelu jest sprawdzany przy wysyłaniu.',
        ], $this->modelsFor($connection, $provider));
    }

    public function resolve(string $selector): AiModel
    {
        [$connection, $id] = array_pad(explode(':', $selector, 2), 2, '');
        if (!isset($this->providers[$connection])) {
            return $this->legacy->resolve($selector);
        }
        foreach ($this->modelsFor($connection, $this->providers[$connection]) as $model) {
            if ($id === $model['id']) {
                return new AiModel(0, 0, $id, $model['name'] ?? $id, 0, null, null, 'llm', null, null, null, $connection);
            }
        }
        throw new AiConnectionException('model_unavailable');
    }

    public function clientFor(AiModel $model): AiClientInterface
    {
        if ($model->connection === null) {
            return $this->legacy->clientFor($model);
        }
        return $this->providers[$model->connection] ?? throw new AiConnectionException('missing_configuration');
    }

    public function supportsImages(string $selector): bool
    {
        $model = $this->resolve($selector);
        if ($model->connection === null) {
            return ZaiEndpointPolicy::supportsImages($model->idModel);
        }
        foreach ($this->modelsFor($model->connection, $this->providers[$model->connection]) as $entry) {
            if ($entry['id'] === $model->idModel) {
                return ($entry['supports_images'] ?? false) === true;
            }
        }
        return false;
    }

    /** @return list<array<string, mixed>> */
    private function modelsFor(string $connection, ChatProviderInterface $provider): array
    {
        if ($this->cacheDir === null || !preg_match('/^[a-z0-9_-]{1,40}$/', $connection)) {
            return $provider->listModels();
        }
        $cacheFile = rtrim($this->cacheDir, '/').'/ai-models-'.$connection.'.json';
        $cached = $this->readCache($cacheFile);
        if ($cached !== null && (time() - $cached['fetched_at']) < $this->cacheTtlSeconds) {
            return $cached['models'];
        }
        try {
            $models = $provider->listModels();
            $this->writeCache($cacheFile, $models);
            return $models;
        } catch (AiConnectionException $error) {
            if ($cached !== null) {
                return $cached['models'];
            }
            throw $error;
        }
    }

    /** @return array{fetched_at: int, models: list<array<string, mixed>>}|null */
    private function readCache(string $path): ?array
    {
        if (!is_file($path)) {
            return null;
        }
        $raw = @file_get_contents($path);
        if (!is_string($raw) || $raw === '') {
            return null;
        }
        try {
            $decoded = json_decode($raw, true, 64, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return null;
        }
        if (!is_array($decoded)
            || !is_int($decoded['fetched_at'] ?? null)
            || !is_array($decoded['models'] ?? null)
            || !array_is_list($decoded['models'])) {
            return null;
        }

        return [
            'fetched_at' => $decoded['fetched_at'],
            'models' => $decoded['models'],
        ];
    }

    /** @param list<array<string, mixed>> $models */
    private function writeCache(string $path, array $models): void
    {
        $dir = dirname($path);
        if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
            return;
        }
        $encoded = json_encode(['fetched_at' => time(), 'models' => $models], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if (!is_string($encoded)) {
            return;
        }
        $tmp = $path.'.'.bin2hex(random_bytes(4)).'.tmp';
        if (@file_put_contents($tmp, $encoded, LOCK_EX) !== false) {
            @rename($tmp, $path);
        }
    }
}
