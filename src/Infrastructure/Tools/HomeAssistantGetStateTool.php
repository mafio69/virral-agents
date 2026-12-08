<?php

declare(strict_types=1);

namespace App\Infrastructure\Tools;

use App\Dto\Agent\ToolContext;
use App\Dto\Agent\ToolResult;
use App\Dto\Agent\ToolRisk;
use GuzzleHttp\Client;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\GuzzleException;

/**
 * Read-only Home Assistant entity state lookup (strictly gated by HomeAssistantPolicy).
 */
final readonly class HomeAssistantGetStateTool implements AgentToolInterface
{
    public const NAME = 'ha_get_state';

    private ClientInterface $httpClient;

    public function __construct(
        private string $baseUrl,
        private string $token,
        private HomeAssistantPolicy $policy = new HomeAssistantPolicy(),
        ?ClientInterface $httpClient = null,
    ) {
        $this->httpClient = $httpClient ?? new Client([
            'base_uri' => rtrim($this->baseUrl, '/').'/',
            'timeout' => 10.0,
            'connect_timeout' => 5.0,
            'http_errors' => false,
        ]);
    }

    public function isConfigured(): bool
    {
        return trim($this->baseUrl) !== '' && trim($this->token) !== '';
    }

    public function name(): string
    {
        return self::NAME;
    }

    public function description(): string
    {
        return 'Odczytaj bieżący stan encji z Home Assistant (np. temperaturę, czujnik, stan światła) wyłącznie z białej listy ha.read_entities.';
    }

    public function schema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'entity_id' => [
                    'type' => 'string',
                    'minLength' => 3,
                    'maxLength' => 120,
                    'description' => 'Identyfikator encji Home Assistant, np. "sensor.temperature_salon" lub "light.salon".',
                ],
            ],
            'required' => ['entity_id'],
            'additionalProperties' => false,
        ];
    }

    public function risk(): ToolRisk
    {
        return ToolRisk::Read;
    }

    public function producesUntrustedData(): bool
    {
        return false;
    }

    public function execute(array $arguments, ToolContext $context): ToolResult
    {
        if (!$this->isConfigured()) {
            return new ToolResult(
                callId: '',
                name: self::NAME,
                output: ['error' => 'missing_configuration', 'message' => 'Integracja Home Assistant nie jest skonfigurowana.'],
                isUntrusted: false,
                status: ToolResult::STATUS_ERROR,
            );
        }

        $entityId = is_string($arguments['entity_id'] ?? null) ? strtolower(trim($arguments['entity_id'])) : '';
        $check = $this->policy->checkRead($entityId);
        if (!$check['allowed']) {
            return new ToolResult(
                callId: '',
                name: self::NAME,
                output: ['error' => $check['error'], 'message' => $check['message'], 'entity_id' => $entityId],
                isUntrusted: false,
                status: ToolResult::STATUS_ERROR,
            );
        }

        try {
            $response = $this->httpClient->request('GET', 'api/states/'.$entityId, [
                'headers' => [
                    'Authorization' => 'Bearer '.$this->token,
                    'Accept' => 'application/json',
                ],
            ]);
        } catch (GuzzleException) {
            return new ToolResult(
                callId: '',
                name: self::NAME,
                output: ['error' => 'connection_failed', 'message' => 'Home Assistant jest chwilowo niedostępny.'],
                isUntrusted: false,
                status: ToolResult::STATUS_ERROR,
            );
        }

        $status = $response->getStatusCode();
        if ($status === 401 || $status === 403) {
            return new ToolResult(
                callId: '',
                name: self::NAME,
                output: ['error' => 'unauthorized', 'message' => 'Token Home Assistant został odrzucony.'],
                isUntrusted: false,
                status: ToolResult::STATUS_ERROR,
            );
        }
        if ($status === 404) {
            return new ToolResult(
                callId: '',
                name: self::NAME,
                output: ['error' => 'not_found', 'message' => 'Nie znaleziono encji w Home Assistant.', 'entity_id' => $entityId],
                isUntrusted: false,
                status: ToolResult::STATUS_ERROR,
            );
        }
        if ($status < 200 || $status >= 300) {
            return new ToolResult(
                callId: '',
                name: self::NAME,
                output: ['error' => 'upstream_error', 'http_status' => $status, 'message' => 'Home Assistant zwrócił błąd podczas odczytu stanu.'],
                isUntrusted: false,
                status: ToolResult::STATUS_ERROR,
            );
        }

        $decoded = json_decode((string) $response->getBody(), true);
        if (!is_array($decoded)) {
            return new ToolResult(
                callId: '',
                name: self::NAME,
                output: ['error' => 'invalid_response', 'message' => 'Nieprawidłowa odpowiedź z Home Assistant.'],
                isUntrusted: false,
                status: ToolResult::STATUS_ERROR,
            );
        }

        $attrs = is_array($decoded['attributes'] ?? null) ? $decoded['attributes'] : [];

        return new ToolResult(
            callId: '',
            name: self::NAME,
            output: [
                'entity_id' => (string) ($decoded['entity_id'] ?? $entityId),
                'state' => (string) ($decoded['state'] ?? ''),
                'friendly_name' => is_string($attrs['friendly_name'] ?? null) ? $attrs['friendly_name'] : null,
                'unit' => is_string($attrs['unit_of_measurement'] ?? null) ? $attrs['unit_of_measurement'] : null,
                'last_changed' => is_string($decoded['last_changed'] ?? null) ? $decoded['last_changed'] : null,
            ],
            isUntrusted: false,
            status: ToolResult::STATUS_OK,
        );
    }
}
