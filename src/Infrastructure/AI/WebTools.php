<?php

declare(strict_types=1);

namespace App\Infrastructure\AI;

use App\Exception\AiConnectionException;
use App\Exception\ValidationException;
use App\Infrastructure\Tools\ToolRegistry;
use App\Infrastructure\Tools\WebFetchTool;
use App\Infrastructure\Tools\WebSearchTool;

final class WebTools
{
    public static function registry(): ToolRegistry
    {
        return new ToolRegistry([
            new WebSearchTool(),
            new WebFetchTool(),
        ]);
    }

    /** Tool declarations for providers (ASK flow: every call needs user consent). */
    public static function definitions(): array
    {
        return self::registry()->definitions();
    }

    /** OpenAI-compatible (function-calling) shape of the tool declarations. */
    public static function compat(): array
    {
        return self::registry()->compat();
    }

    /** Parses a model tool call into a pending search/fetch action; malformed input is rejected. */
    public static function request(string $name, mixed $arguments): array
    {
        $registry = self::registry();
        if (!$registry->has($name)) {
            throw new AiConnectionException('invalid_response');
        }

        try {
            $validated = $registry->validateArguments($name, $arguments);
            $tool = $registry->get($name);
            if ($tool instanceof WebSearchTool) {
                return $tool->parseRequest($validated);
            }
            if ($tool instanceof WebFetchTool) {
                return $tool->parseRequest($validated);
            }
        } catch (ValidationException) {
            throw new AiConnectionException('invalid_response');
        }

        throw new AiConnectionException('invalid_response');
    }
}
