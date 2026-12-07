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
 * Mutating Todoist task creation tool (ToolRisk::Write — always requires explicit approval).
 */
final readonly class TodoistAddTaskTool implements AgentToolInterface
{
    public const NAME = 'todoist_add_task';
    public const DEFAULT_BASE_URI = 'https://api.todoist.com/api/v1/';

    private ClientInterface $httpClient;

    public function __construct(
        private string $apiKey,
        ?ClientInterface $httpClient = null,
        private string $baseUri = self::DEFAULT_BASE_URI,
    ) {
        $this->httpClient = $httpClient ?? new Client([
            'base_uri' => rtrim($this->baseUri, '/').'/',
            'timeout' => 15.0,
            'connect_timeout' => 5.0,
            'http_errors' => false,
        ]);
    }

    public function isConfigured(): bool
    {
        return trim($this->apiKey) !== '';
    }

    public function name(): string
    {
        return self::NAME;
    }

    public function description(): string
    {
        return 'Dodaj nowe zadanie do Todoist użytkownika (akcja zapisu — wymaga zatwierdzenia Allow przez użytkownika).';
    }

    public function schema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'content' => [
                    'type' => 'string',
                    'minLength' => 1,
                    'maxLength' => 500,
                    'description' => 'Treść zadania w Todoist, np. "Kupić kawę".',
                ],
                'description' => [
                    'type' => 'string',
                    'maxLength' => 2000,
                    'description' => 'Opcjonalny dodatkowy opis zadania.',
                ],
                'due_string' => [
                    'type' => 'string',
                    'maxLength' => 120,
                    'description' => 'Opcjonalny termin słowny w języku naturalnym, np. "tomorrow", "jutro", "2026-12-09".',
                ],
                'priority' => [
                    'type' => 'integer',
                    'minimum' => 1,
                    'maximum' => 4,
                    'description' => 'Opcjonalny priorytet Todoist od 1 (zwykły) do 4 (pilny).',
                ],
            ],
            'required' => ['content'],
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

    public function execute(array $arguments, ToolContext $context): ToolResult
    {
        if (!$this->isConfigured()) {
            return new ToolResult(
                callId: '',
                name: self::NAME,
                output: ['error' => 'missing_configuration', 'message' => 'Integracja Todoist nie jest skonfigurowana.'],
                isUntrusted: false,
                status: ToolResult::STATUS_ERROR,
            );
        }

        $content = is_string($arguments['content'] ?? null) ? trim($arguments['content']) : '';
        if ($content === '') {
            return new ToolResult(
                callId: '',
                name: self::NAME,
                output: ['error' => 'invalid_arguments', 'message' => 'Treść zadania nie może być pusta.'],
                isUntrusted: false,
                status: ToolResult::STATUS_ERROR,
            );
        }

        $payload = ['content' => $content];
        if (is_string($arguments['description'] ?? null) && trim($arguments['description']) !== '') {
            $payload['description'] = trim($arguments['description']);
        }
        if (is_string($arguments['due_string'] ?? null) && trim($arguments['due_string']) !== '') {
            $payload['due_string'] = trim($arguments['due_string']);
        }
        if (is_int($arguments['priority'] ?? null)) {
            $payload['priority'] = $arguments['priority'];
        }

        try {
            $response = $this->httpClient->request('POST', 'tasks', [
                'headers' => [
                    'Authorization' => 'Bearer '.$this->apiKey,
                    'Accept' => 'application/json',
                    'Content-Type' => 'application/json',
                ],
                'json' => $payload,
            ]);
        } catch (GuzzleException) {
            return new ToolResult(
                callId: '',
                name: self::NAME,
                output: ['error' => 'connection_failed', 'message' => 'Nie udało się połączyć z Todoist.'],
                isUntrusted: false,
                status: ToolResult::STATUS_ERROR,
            );
        }

        $status = $response->getStatusCode();
        $body = (string) $response->getBody();

        if ($status === 401 || $status === 403) {
            return new ToolResult(
                callId: '',
                name: self::NAME,
                output: ['error' => 'unauthorized', 'message' => 'Klucz API Todoist został odrzucony.'],
                isUntrusted: false,
                status: ToolResult::STATUS_ERROR,
            );
        }

        if ($status < 200 || $status >= 300) {
            return new ToolResult(
                callId: '',
                name: self::NAME,
                output: ['error' => 'upstream_error', 'http_status' => $status, 'message' => 'Todoist zwrócił błąd podczas tworzenia zadania.'],
                isUntrusted: false,
                status: ToolResult::STATUS_ERROR,
            );
        }

        $decoded = json_decode($body, true);
        if (!is_array($decoded)) {
            return new ToolResult(
                callId: '',
                name: self::NAME,
                output: ['error' => 'invalid_response', 'message' => 'Nieprawidłowa odpowiedź z Todoist.'],
                isUntrusted: false,
                status: ToolResult::STATUS_ERROR,
            );
        }

        $due = null;
        if (is_array($decoded['due'] ?? null)) {
            $due = is_string($decoded['due']['date'] ?? null)
                ? $decoded['due']['date']
                : (is_string($decoded['due']['string'] ?? null) ? $decoded['due']['string'] : null);
        }

        return new ToolResult(
            callId: '',
            name: self::NAME,
            output: [
                'created' => true,
                'id' => (string) ($decoded['id'] ?? ''),
                'content' => (string) ($decoded['content'] ?? $content),
                'due' => $due,
                'priority' => (int) ($decoded['priority'] ?? ($payload['priority'] ?? 1)),
                'url' => is_string($decoded['url'] ?? null) ? $decoded['url'] : null,
            ],
            isUntrusted: false,
            status: ToolResult::STATUS_OK,
        );
    }
}
