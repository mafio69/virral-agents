<?php

declare(strict_types=1);

namespace App\Infrastructure\Tools;

use App\Dto\Agent\ToolContext;
use App\Dto\Agent\ToolResult;
use App\Dto\Agent\ToolRisk;
use App\Exception\ValidationException;
use App\Infrastructure\Search\SearchException;
use App\Infrastructure\Search\WebPageFetcherInterface;

/**
 * Web page fetch tool definition (ASK flow by default: execute() never hits HTTP;
 * executeLive() is only invoked by AgentRunner::runResearchLoop() after initial user approval).
 */
final readonly class WebFetchTool implements AgentToolInterface
{
    public const NAME = 'web_fetch';
    public const MAX_URL_BYTES = 4096;

    public function __construct(
        private ?WebPageFetcherInterface $pageFetcher = null,
    ) {
    }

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

    /**
     * Fetches a public web page strictly inside an already user-approved agent research loop.
     *
     * @param array<string, mixed> $arguments
     */
    public function executeLive(array $arguments): ToolResult
    {
        if ($this->pageFetcher === null) {
            return new ToolResult(
                callId: '',
                name: self::NAME,
                output: ['error' => 'missing_configuration'],
                isUntrusted: true,
                status: ToolResult::STATUS_ERROR,
            );
        }

        try {
            $pending = $this->parseRequest($arguments);
            $page = $this->pageFetcher->fetch($pending['url']);

            return new ToolResult(
                callId: '',
                name: self::NAME,
                output: [
                    'url' => $page['url'],
                    'text' => $page['text'],
                    'truncated' => $page['truncated'],
                ],
                isUntrusted: true,
                status: ToolResult::STATUS_OK,
            );
        } catch (ValidationException $e) {
            return new ToolResult(
                callId: '',
                name: self::NAME,
                output: ['error' => 'validation', 'message' => $e->getMessage()],
                isUntrusted: true,
                status: ToolResult::STATUS_ERROR,
            );
        } catch (SearchException $e) {
            return new ToolResult(
                callId: '',
                name: self::NAME,
                output: ['error' => $e->reason, 'stage' => $e->stage],
                isUntrusted: true,
                status: ToolResult::STATUS_ERROR,
            );
        }
    }
}
