<?php

declare(strict_types=1);

namespace App\Infrastructure\AI;

/**
 * Merges consecutive messages with the same conversational role so strict providers
 * (Anthropic, Gemini, DeepSeek, Perplexity/OpenRouter) never reject compacted histories
 * or synthesis prompts appended right after tool results.
 */
final class MessageRoleNormalizer
{
    /**
     * @param list<array<string, mixed>> $messages
     * @return list<array<string, mixed>>
     */
    public static function normalize(array $messages): array
    {
        $normalized = [];
        foreach ($messages as $message) {
            $role = $message['role'] ?? null;
            if (!is_string($role)) {
                $normalized[] = $message;
                continue;
            }
            $lastIndex = count($normalized) - 1;
            if ($lastIndex >= 0
                && ($normalized[$lastIndex]['role'] ?? null) === $role
                && in_array($role, ['system', 'developer', 'user', 'assistant'], true)
                && !isset($normalized[$lastIndex]['tool_calls'])
                && !isset($message['tool_calls'])) {
                $normalized[$lastIndex]['content'] = self::mergeContent(
                    $normalized[$lastIndex]['content'],
                    $message['content'],
                );
                continue;
            }
            $normalized[] = $message;
        }

        return $normalized;
    }

    /**
     * Merges consecutive role-keyed block arrays (e.g. Anthropic `content` blocks or Gemini `parts`).
     *
     * @param list<array<string, mixed>> $turns
     * @return list<array<string, mixed>>
     */
    public static function mergeTurnBlocks(array $turns, string $blocksKey): array
    {
        $merged = [];
        foreach ($turns as $turn) {
            $role = $turn['role'] ?? null;
            $blocks = $turn[$blocksKey] ?? null;
            $lastIndex = count($merged) - 1;
            if ($lastIndex >= 0
                && is_string($role)
                && ($merged[$lastIndex]['role'] ?? null) === $role
                && is_array($blocks)
                && is_array($merged[$lastIndex][$blocksKey] ?? null)) {
                foreach ($blocks as $block) {
                    $merged[$lastIndex][$blocksKey][] = $block;
                }
                continue;
            }
            $merged[] = $turn;
        }

        return $merged;
    }

    /**
     * @param string|list<array<string, mixed>> $first
     * @param string|list<array<string, mixed>> $second
     * @return string|list<array<string, mixed>>
     */
    private static function mergeContent(string|array $first, string|array $second): string|array
    {
        if (is_string($first) && is_string($second)) {
            return $first."\n\n".$second;
        }
        $firstParts = is_string($first) ? [['type' => 'text', 'text' => $first]] : $first;
        $secondParts = is_string($second) ? [['type' => 'text', 'text' => $second]] : $second;

        return [...$firstParts, ...$secondParts];
    }
}
