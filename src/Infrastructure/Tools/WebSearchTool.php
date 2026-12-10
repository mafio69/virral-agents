<?php

declare(strict_types=1);

namespace App\Infrastructure\Tools;

use App\Dto\Agent\ToolContext;
use App\Dto\Agent\ToolResult;
use App\Dto\Agent\ToolRisk;
use App\Dto\Chat\SearchQuery;
use App\Dto\Chat\SearchQueryBuilder;
use App\Exception\ValidationException;

/**
 * Web search tool definition (ASK flow: always ExternalRead, never executes WWW directly).
 */
final readonly class WebSearchTool implements AgentToolInterface
{
    public const NAME = 'web_search';

    public function name(): string
    {
        return self::NAME;
    }

    public function description(): string
    {
        return 'Poproś użytkownika o zgodę na jedno wyszukanie publicznych informacji. Nic nie zostanie wykonane przed Allow. Możesz zawęzić wyniki: słowa wymagane (must_have), wykluczone (exclude), dokładna fraza (exact_phrase) i domeny (sites). Nie przekazuj danych prywatnych.';
    }

    public function schema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'query' => ['type' => 'string', 'description' => 'Zapytanie podstawowe.'],
                'must_have' => ['type' => 'array', 'items' => ['type' => 'string'], 'maxItems' => 10, 'description' => 'Słowa, które muszą wystąpić w wynikach.'],
                'exclude' => ['type' => 'array', 'items' => ['type' => 'string'], 'maxItems' => 10, 'description' => 'Słowa, które nie mogą wystąpić w wynikach.'],
                'exact_phrase' => ['type' => 'string', 'description' => 'Dokładna fraza, jaka ma wystąpić w wynikach.'],
                'sites' => ['type' => 'array', 'items' => ['type' => 'string'], 'maxItems' => 5, 'description' => 'Ograniczenie wyników do domen, np. wikipedia.org.'],
            ],
            'required' => ['query'],
            'additionalProperties' => false,
        ];
    }

    public function risk(): ToolRisk
    {
        return ToolRisk::ExternalRead;
    }

    public function producesUntrustedData(): bool
    {
        return true;
    }

    /**
     * Validates and normalizes search parameters into a pending ASK action payload.
     *
     * @param array<string, mixed> $arguments
     * @return array<string, mixed>
     */
    public function parseRequest(array $arguments): array
    {
        $query = SearchQuery::fromArray($arguments);
        // Filters cannot stand alone: a whitespace-only base query is malformed tool input.
        if ($query->query === '') {
            throw new ValidationException('Zapytanie wyszukiwania nie może być puste.');
        }
        SearchQueryBuilder::build($query);

        return ['kind' => 'search', ...$query->toArray()];
    }

    public function execute(array $arguments, ToolContext $context): ToolResult
    {
        $pending = $this->parseRequest($arguments);

        return new ToolResult(
            callId: '',
            name: self::NAME,
            output: $pending,
            isUntrusted: true,
            status: ToolResult::STATUS_PENDING_APPROVAL,
        );
    }
}
