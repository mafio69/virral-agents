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
 * Read-only Todoist tasks lookup tool (uses TODOIST_API_KEY exclusively from process env).
 */
final readonly class TodoistFindTasksTool implements AgentToolInterface
{
    public const NAME = 'todoist_find_tasks';
    public const DEFAULT_BASE_URI = 'https://api.todoist.com/api/v1/';
    private const DEFAULT_LIMIT = 20;
    private const MAX_LIMIT = 50;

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
        return 'Odczytaj listę aktywnych zadań użytkownika z Todoist (tylko odczyt). Możesz podać filtr Todoist, np. "today", "overdue", "p1", albo zostawić pusty, aby pobrać bieżące zadania.';
    }

    public function schema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'filter' => [
                    'type' => 'string',
                    'maxLength' => 200,
                    'description' => 'Opcjonalny filtr Todoist, np. "today", "overdue", "7 days".',
                ],
                'limit' => [
                    'type' => 'integer',
                    'minimum' => 1,
                    'maximum' => self::MAX_LIMIT,
                    'description' => 'Maksymalna liczba zwróconych zadań (1–50, domyślnie 20).',
                ],
            ],
            'required' => [],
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
                output: ['error' => 'missing_configuration', 'message' => 'Integracja Todoist nie jest skonfigurowana.'],
                isUntrusted: false,
                status: ToolResult::STATUS_ERROR,
            );
        }

        $filter = is_string($arguments['filter'] ?? null) ? trim($arguments['filter']) : '';
        $limit = is_int($arguments['limit'] ?? null) ? $arguments['limit'] : self::DEFAULT_LIMIT;

        $query = ['limit' => $limit];
        if ($filter !== '') {
            $query['filter'] = $filter;
        }

        try {
            $response = $this->httpClient->request('GET', 'tasks', [
                'headers' => [
                    'Authorization' => 'Bearer '.$this->apiKey,
                    'Accept' => 'application/json',
                ],
                'query' => $query,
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
        if ($status === 401 || $status === 403) {
            return new ToolResult(
                callId: '',
                name: self::NAME,
                output: ['error' => 'unauthorized', 'message' => 'Odrzucono autoryzację Todoist.'],
                isUntrusted: false,
                status: ToolResult::STATUS_ERROR,
            );
        }
        if ($status < 200 || $status >= 300) {
            return new ToolResult(
                callId: '',
                name: self::NAME,
                output: ['error' => 'upstream_error', 'message' => 'Todoist zwrócił błąd podczas pobierania zadań.'],
                isUntrusted: false,
                status: ToolResult::STATUS_ERROR,
            );
        }

        try {
            $decoded = json_decode((string) $response->getBody(), true, 16, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return new ToolResult(
                callId: '',
                name: self::NAME,
                output: ['error' => 'invalid_response', 'message' => 'Nieprawidłowa odpowiedź Todoist.'],
                isUntrusted: false,
                status: ToolResult::STATUS_ERROR,
            );
        }

        $rawTasks = $this->extractTasks($decoded);
        if ($rawTasks === null) {
            return new ToolResult(
                callId: '',
                name: self::NAME,
                output: ['error' => 'invalid_response', 'message' => 'Nieprawidłowa struktura zadań z Todoist.'],
                isUntrusted: false,
                status: ToolResult::STATUS_ERROR,
            );
        }

        $tasks = [];
        foreach (array_slice($rawTasks, 0, $limit) as $entry) {
            if (!is_array($entry)) {
                continue;
            }
            $due = is_array($entry['due'] ?? null) ? ($entry['due']['date'] ?? $entry['due']['string'] ?? null) : null;
            $tasks[] = [
                'id' => isset($entry['id']) ? (string) $entry['id'] : '',
                'content' => is_string($entry['content'] ?? null) ? $entry['content'] : '',
                'description' => is_string($entry['description'] ?? null) ? $entry['description'] : '',
                'priority' => is_int($entry['priority'] ?? null) ? $entry['priority'] : 1,
                'due' => is_string($due) ? $due : null,
                'labels' => is_array($entry['labels'] ?? null) ? array_values(array_filter($entry['labels'], 'is_string')) : [],
            ];
        }

        return new ToolResult(
            callId: '',
            name: self::NAME,
            output: [
                'count' => count($tasks),
                'filter' => $filter !== '' ? $filter : null,
                'tasks' => $tasks,
            ],
            isUntrusted: false,
            status: ToolResult::STATUS_OK,
        );
    }

    /** @return list<mixed>|null */
    private function extractTasks(mixed $decoded): ?array
    {
        if (!is_array($decoded)) {
            return null;
        }
        if (array_is_list($decoded)) {
            return $decoded;
        }
        if (isset($decoded['results']) && is_array($decoded['results']) && array_is_list($decoded['results'])) {
            return $decoded['results'];
        }

        return null;
    }
}
