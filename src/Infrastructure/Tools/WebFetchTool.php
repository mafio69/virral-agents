<?php

declare(strict_types=1);

namespace App\Infrastructure\Tools;

use App\Dto\Agent\ToolContext;
use App\Dto\Agent\ToolResult;
use App\Dto\Agent\ToolRisk;
use App\Exception\ValidationException;

/**
 * Web page fetch tool definition (ASK flow: always ExternalRead, never executes HTTP directly).
 */
final readonly class WebFetchTool implements AgentToolInterface
{
    public const NAME = 'web_fetch';
    public const MAX_URL_BYTES = 4096;

    public function name(): string
    {
        return self::NAME;
    }

    public function description(): string
    {
        return 'Poproś o osobną zgodę na przeczytanie konkretnej publicznej strony. Nie twierdź, że strona jest przeczytana przed otrzymaniem jej treści.';
    }

    public function schema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'url' => ['type' => 'string'],
            ],
            'required' => ['url'],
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
     * Validates fetch URL and produces a pending ASK action payload.
     *
     * @param array<string, mixed> $arguments
     * @return array{kind: string, url: string}
     */
    public function parseRequest(array $arguments): array
    {
        $url = $arguments['url'] ?? null;
        if (!is_string($url)) {
            throw new ValidationException('Nieprawidłowy adres URL.');
        }
        $trimmed = trim($url);
        if ($trimmed === '' || strlen($url) > self::MAX_URL_BYTES) {
            throw new ValidationException('Nieprawidłowy adres URL.');
        }

        return ['kind' => 'fetch', 'url' => $trimmed];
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
