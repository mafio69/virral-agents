<?php

declare(strict_types=1);

namespace App\Infrastructure\Tools;

use App\Dto\Agent\ToolContext;
use App\Dto\Agent\ToolResult;
use App\Dto\Agent\ToolRisk;
use App\Exception\ValidationException;
use App\Repository\AgentMemoryRepository;

/**
 * Saves a long-term fact, preference, rule or project note into the user's encrypted /agents memory.
 * Marked as ToolRisk::Write so every save requires explicit Allow/Deny confirmation
 * and is physically blocked whenever untrusted external content (mail/calendar/web) taints the run.
 */
final readonly class AgentMemorySaveTool implements AgentToolInterface
{
    public const NAME = 'memory_save';

    public function __construct(private AgentMemoryRepository $memoryRepository)
    {
    }

    public function name(): string
    {
        return self::NAME;
    }

    public function description(): string
    {
        return 'Zapisz ważny fakt, preferencję, zasadę lub informację o projekcie do długoterminowej, szyfrowanej pamięci użytkownika w zakładce Moi Agenci. Zawsze wymaga zatwierdzenia Allow przez użytkownika. Nigdy nie zapisuj haseł ani tokenów.';
    }

    public function schema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'category' => [
                    'type' => 'string',
                    'enum' => AgentMemoryRepository::CATEGORIES,
                    'description' => 'Kategoria wpisu: preference (preferencja), fact (fakt), rule (zasada), project (projekt).',
                ],
                'title' => [
                    'type' => 'string',
                    'minLength' => 1,
                    'maxLength' => AgentMemoryRepository::MAX_TITLE_LENGTH,
                    'description' => 'Krótki, czytelny tytuł wpisu pamięci (do 120 znaków).',
                ],
                'content' => [
                    'type' => 'string',
                    'minLength' => 1,
                    'maxLength' => AgentMemoryRepository::MAX_CONTENT_LENGTH,
                    'description' => 'Zwięzła treść faktu, preferencji lub zasady do zapamiętania (do 1000 znaków, bez sekretów).',
                ],
            ],
            'required' => ['category', 'title', 'content'],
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
        if ($context->userId <= 0) {
            return new ToolResult(
                callId: '',
                name: self::NAME,
                output: ['error' => 'missing_user', 'message' => 'Brak zidentyfikowanego użytkownika dla zapisu pamięci.'],
                isUntrusted: false,
                status: ToolResult::STATUS_ERROR,
            );
        }

        $category = is_string($arguments['category'] ?? null) ? $arguments['category'] : 'fact';
        $title = is_string($arguments['title'] ?? null) ? $arguments['title'] : '';
        $content = is_string($arguments['content'] ?? null) ? $arguments['content'] : '';

        try {
            $saved = $this->memoryRepository->create($context->userId, $category, $title, $content);
        } catch (ValidationException $error) {
            return new ToolResult(
                callId: '',
                name: self::NAME,
                output: ['error' => 'validation_failed', 'message' => $error->getMessage()],
                isUntrusted: false,
                status: ToolResult::STATUS_ERROR,
            );
        }

        return new ToolResult(
            callId: '',
            name: self::NAME,
            output: [
                'saved' => true,
                'id' => $saved['id'],
                'category' => $saved['category'],
                'title' => $saved['title'],
            ],
            isUntrusted: false,
            status: ToolResult::STATUS_OK,
        );
    }
}
