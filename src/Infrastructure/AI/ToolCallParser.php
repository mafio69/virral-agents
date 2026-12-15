<?php

declare(strict_types=1);

namespace App\Infrastructure\AI;

use App\Dto\Agent\ToolCall;
use App\Dto\Agent\ToolResult;
use App\Exception\ValidationException;
use App\Infrastructure\Tools\ToolRegistry;

/** Shared neutral-to-provider formatting and safe parsing for agent tool calls. */
final class ToolCallParser
{
    /** @param array<string, mixed> $metadata */
    public static function parse(ToolRegistry $tools, mixed $callId, mixed $name, mixed $rawArguments, array $metadata = []): ToolCall
    {
        $normalizedId = is_string($callId) && trim($callId) !== ''
            ? trim($callId)
            : 'call_'.bin2hex(random_bytes(8));

        if (!is_string($name) || trim($name) === '') {
            $metadata['validation_error'] = 'Brak poprawnej nazwy narzędzia.';
            return new ToolCall($normalizedId, 'unknown_tool', [], $metadata);
        }

        $toolName = trim($name);
        if (!$tools->has($toolName)) {
            $available = array_map(static fn (array $def): string => (string) ($def['name'] ?? ''), $tools->definitions());
            $metadata['validation_error'] = sprintf(
                'Narzędzie „%s” nie jest dostępne w tej sesji. Dostępne narzędzia: %s.',
                $toolName,
                $available !== [] ? implode(', ', $available) : 'brak',
            );
            return new ToolCall($normalizedId, $toolName, [], $metadata);
        }

        try {
            $arguments = $tools->validateArguments($toolName, $rawArguments);
        } catch (ValidationException $e) {
            $metadata['validation_error'] = sprintf(
                'Nieprawidłowe argumenty dla narzędzia „%s”: %s Popraw wywołanie zgodnie ze schematem.',
                $toolName,
                $e->getMessage(),
            );
            return new ToolCall($normalizedId, $toolName, [], $metadata);
        }

        return new ToolCall($normalizedId, $toolName, $arguments, $metadata);
    }

    /**
     * Translates neutral history entries (including assistant_tool_call and tool_result)
     * into OpenAI Chat Completions message objects.
     *
     * @param list<array<string, mixed>> $messages
     * @return list<array<string, mixed>>
     */
    public static function toOpenAiChatMessages(array $messages): array
    {
        $converted = [];
        foreach ($messages as $message) {
            $role = $message['role'] ?? null;
            if ($role === 'assistant_tool_call' && ($message['call'] ?? null) instanceof ToolCall) {
                $call = $message['call'];
                $argsJson = (string) json_encode(
                    $call->arguments === [] ? (object) [] : $call->arguments,
                    JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES,
                );
                $converted[] = [
                    'role' => 'assistant',
                    'content' => null,
                    'tool_calls' => [[
                        'id' => $call->callId,
                        'type' => 'function',
                        'function' => [
                            'name' => $call->name,
                            'arguments' => $argsJson,
                        ],
                    ]],
                ];
                continue;
            }
            if ($role === 'tool_result' && ($message['result'] ?? null) instanceof ToolResult) {
                $result = $message['result'];
                $converted[] = [
                    'role' => 'tool',
                    'tool_call_id' => $result->callId,
                    'content' => $result->outputJson(),
                ];
                continue;
            }
            $converted[] = $message;
        }

        return $converted;
    }
}
