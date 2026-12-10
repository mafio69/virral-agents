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
 * Mutating Home Assistant service call (ToolRisk::Write — always requires explicit Allow/Deny,
 * allowlist check in ha.write_services and non-overridable PHP hard blocks for critical domains).
 */
final readonly class HomeAssistantCallServiceTool implements AgentToolInterface
{
    public const NAME = 'ha_call_service';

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
        return 'Wywołaj dozwoloną usługę w Home Assistant (np. light.turn_on, light.turn_off, scene.turn_on) dla encji z białej listy. Dla light.zarowki używaj bieli i pełnej jasności (brightness_pct 100, color_temp_kelvin 4000), dla lampki white 255. Usługa scene.turn_on nie przyjmuje żadnych dodatkowych parametrów. Zawsze wymaga zatwierdzenia Allow przez użytkownika.';
    }

    public function schema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'domain' => [
                    'type' => 'string',
                    'minLength' => 1,
                    'maxLength' => 64,
                    'description' => 'Domena usługi Home Assistant, np. "light", "switch".',
                ],
                'service' => [
                    'type' => 'string',
                    'minLength' => 1,
                    'maxLength' => 64,
                    'description' => 'Nazwa usługi, np. "turn_on", "turn_off", "toggle".',
                ],
                'entity_id' => [
                    'type' => 'string',
                    'minLength' => 3,
                    'maxLength' => 120,
                    'description' => 'Docelowa encja Home Assistant, np. "light.salon".',
                ],
                'brightness_pct' => [
                    'type' => 'integer',
                    'minimum' => 1,
                    'maximum' => 100,
                    'description' => 'Opcjonalna jasność światła w procentach (1–100).',
                ],
                'white' => [
                    'type' => 'integer',
                    'minimum' => 0,
                    'maximum' => 255,
                    'description' => 'Opcjonalny tryb bieli bez koloru (0–255, np. 255 dla lampki).',
                ],
                'color_temp_kelvin' => [
                    'type' => 'integer',
                    'minimum' => 2000,
                    'maximum' => 6666,
                    'description' => 'Opcjonalna temperatura barwowa bieli w kelwinach (2000–6666, np. 4000).',
                ],
            ],
            'required' => ['domain', 'service', 'entity_id'],
            'additionalProperties' => false,
        ];
    }

    public function risk(): ToolRisk
    {
        return ToolRisk::Write;
    }

    public function producesUntrustedData(): bool
    {
        return false;
    }

    /**
     * Checks HomeAssistantPolicy before showing an Allow/Deny card so critical domains
     * and non-allowlisted services are blocked immediately and logged as blocked.
     *
     * @param array<string, mixed> $arguments
     * @return array{allowed: bool, error: string|null, message: string|null}
     */
    public function preflightCheck(array $arguments): array
    {
        $domain = is_string($arguments['domain'] ?? null) ? strtolower(trim($arguments['domain'])) : '';
        $service = is_string($arguments['service'] ?? null) ? strtolower(trim($arguments['service'])) : '';
        $entityId = is_string($arguments['entity_id'] ?? null) ? strtolower(trim($arguments['entity_id'])) : '';

        return $this->policy->checkWrite($domain, $service, $entityId);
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

        $domain = is_string($arguments['domain'] ?? null) ? strtolower(trim($arguments['domain'])) : '';
        $service = is_string($arguments['service'] ?? null) ? strtolower(trim($arguments['service'])) : '';
        $entityId = is_string($arguments['entity_id'] ?? null) ? strtolower(trim($arguments['entity_id'])) : '';

        $check = $this->policy->checkWrite($domain, $service, $entityId);
        if (!$check['allowed']) {
            return new ToolResult(
                callId: '',
                name: self::NAME,
                output: [
                    'error' => $check['error'],
                    'message' => $check['message'],
                    'domain' => $domain,
                    'service' => $service,
                    'entity_id' => $entityId,
                ],
                isUntrusted: false,
                status: ToolResult::STATUS_ERROR,
            );
        }

        $payload = ['entity_id' => $entityId];
        $hasLightParams = (array_key_exists('brightness_pct', $arguments) && $arguments['brightness_pct'] !== null)
            || (array_key_exists('white', $arguments) && $arguments['white'] !== null)
            || (array_key_exists('color_temp_kelvin', $arguments) && $arguments['color_temp_kelvin'] !== null);
        if ($domain === 'scene' && $hasLightParams) {
            return new ToolResult(
                callId: '',
                name: self::NAME,
                output: ['error' => 'invalid_parameter', 'message' => 'Usługa scene.turn_on nie przyjmuje żadnych dodatkowych parametrów (tylko entity_id).'],
                isUntrusted: false,
                status: ToolResult::STATUS_ERROR,
            );
        }
        if (array_key_exists('brightness_pct', $arguments) && $arguments['brightness_pct'] !== null) {
            if (!is_int($arguments['brightness_pct']) || $arguments['brightness_pct'] < 1 || $arguments['brightness_pct'] > 100) {
                return new ToolResult(
                    callId: '',
                    name: self::NAME,
                    output: ['error' => 'invalid_parameter', 'message' => 'Parametr brightness_pct musi być liczbą całkowitą z zakresu 1–100.'],
                    isUntrusted: false,
                    status: ToolResult::STATUS_ERROR,
                );
            }
            $payload['brightness_pct'] = $arguments['brightness_pct'];
        }
        if (array_key_exists('white', $arguments) && $arguments['white'] !== null) {
            if (!is_int($arguments['white']) || $arguments['white'] < 0 || $arguments['white'] > 255) {
                return new ToolResult(
                    callId: '',
                    name: self::NAME,
                    output: ['error' => 'invalid_parameter', 'message' => 'Parametr white musi być liczbą całkowitą z zakresu 0–255.'],
                    isUntrusted: false,
                    status: ToolResult::STATUS_ERROR,
                );
            }
            $payload['white'] = $arguments['white'];
        }
        if (array_key_exists('color_temp_kelvin', $arguments) && $arguments['color_temp_kelvin'] !== null) {
            if (!is_int($arguments['color_temp_kelvin']) || $arguments['color_temp_kelvin'] < 2000 || $arguments['color_temp_kelvin'] > 6666) {
                return new ToolResult(
                    callId: '',
                    name: self::NAME,
                    output: ['error' => 'invalid_parameter', 'message' => 'Parametr color_temp_kelvin musi być liczbą całkowitą z zakresu 2000–6666.'],
                    isUntrusted: false,
                    status: ToolResult::STATUS_ERROR,
                );
            }
            $payload['color_temp_kelvin'] = $arguments['color_temp_kelvin'];
        }

        try {
            $response = $this->httpClient->request('POST', 'api/services/'.$domain.'/'.$service, [
                'headers' => [
                    'Authorization' => 'Bearer '.$this->token,
                    'Accept' => 'application/json',
                    'Content-Type' => 'application/json',
                ],
                'json' => $payload,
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
        if ($status < 200 || $status >= 300) {
            return new ToolResult(
                callId: '',
                name: self::NAME,
                output: ['error' => 'upstream_error', 'http_status' => $status, 'message' => 'Home Assistant zwrócił błąd podczas wywołania usługi.'],
                isUntrusted: false,
                status: ToolResult::STATUS_ERROR,
            );
        }

        return new ToolResult(
            callId: '',
            name: self::NAME,
            output: [
                'executed' => true,
                'domain' => $domain,
                'service' => $service,
                'entity_id' => $entityId,
            ],
            isUntrusted: false,
            status: ToolResult::STATUS_OK,
        );
    }
}
