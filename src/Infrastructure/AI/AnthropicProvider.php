<?php

declare(strict_types=1);

namespace App\Infrastructure\AI;

use App\Dto\Agent\AgentModelReply;
use App\Dto\Agent\ToolCall;
use App\Dto\Agent\ToolResult;
use App\Exception\AiConnectionException;
use App\Infrastructure\Tools\ToolRegistry;

final class AnthropicProvider implements ChatProviderInterface, WebToolClientInterface, AgentToolClientInterface
{
    private ?array $models = null;

    public function __construct(private readonly ProviderTransport $transport)
    {
    }
    public function isConfigured(): bool
    {
        return $this->transport->isConfigured();
    }
    public function id(): string
    {
        return 'anthropic';
    }
    public function name(): string
    {
        return 'Anthropic / Claude';
    }

    public function listModels(): array
    {
        if ($this->models !== null) {
            return $this->models;
        }
        $models = [];
        $cursor = null;
        $seen = [];
        for ($page = 0; $page < 20; $page++) {
            $body = $this->transport->request('GET', 'models', query: ['limit' => 100, ...($cursor !== null ? ['after_id' => $cursor] : [])]);
            $data = $body['data'] ?? null;
            if (!is_array($data) || !array_is_list($data)) {
                throw new AiConnectionException('invalid_response');
            }
            foreach ($data as $entry) {
                $id = is_array($entry) ? ($entry['id'] ?? null) : null;
                if (!is_string($id) || !preg_match('/^claude-[a-zA-Z0-9._-]{1,150}$/D', $id)) {
                    continue;
                }
                if (($entry['lifecycle'] ?? '') === 'retired') {
                    continue;
                }
                $models[$id] = ['id' => $id, 'name' => is_string($entry['display_name'] ?? null) ? $entry['display_name'] : $id,
                    'supports_images' => ($entry['capabilities']['image_input']['supported'] ?? (bool)preg_match('/^claude-(?:3|[4-9]|opus|sonnet|haiku|fable)/', $id)) === true];
            }
            if (($body['has_more'] ?? false) === false) {
                return $this->models = array_values($models);
            }
            $cursor = $body['last_id'] ?? null;
            if (!is_string($cursor) || !preg_match('/^[a-zA-Z0-9._-]{1,200}$/D', $cursor) || isset($seen[$cursor])) {
                throw new AiConnectionException('invalid_response');
            }
            $seen[$cursor] = true;
        }
        throw new AiConnectionException('invalid_response');
    }

    public function generate(array $messages, ?string $model = null): string
    {
        return $this->reply($messages, $model, false)->text;
    }

    public function generateWebReply(array $messages, string $model): \App\Dto\AI\AiReply
    {
        return $this->reply($messages, $model, true);
    }

    public function generateWithToolCalls(array $messages, ToolRegistry $tools, string $model): AgentModelReply
    {
        $hasTools = !$tools->isEmpty();
        [$system, $conversation] = $this->formatMessages($messages);
        $conversation = MessageRoleNormalizer::mergeTurnBlocks($conversation, 'content');
        $body = $this->transport->request('POST', 'messages', [
            'model' => $model,
            'max_tokens' => 16384,
            'messages' => $conversation,
            ...($system !== [] ? ['system' => $system] : []),
            ...($hasTools ? ['tools' => $tools->anthropic(), 'tool_choice' => ['type' => 'auto']] : []),
        ]);
        if (isset($body['error'])) {
            throw new AiConnectionException('invalid_response');
        }
        $usage = is_array($body['usage'] ?? null) ? $body['usage'] : null;
        $text = [];
        $toolCalls = [];
        foreach ($body['content'] ?? [] as $part) {
            if ($hasTools && ($part['type'] ?? '') === 'tool_use') {
                $toolCalls[] = ToolCallParser::parse($tools, $part['id'] ?? null, $part['name'] ?? null, $part['input'] ?? null);
                continue;
            }
            if (($part['type'] ?? '') === 'text' && is_string($part['text'] ?? null)) {
                $text[] = $part['text'];
            }
        }
        if ($toolCalls !== []) {
            return new AgentModelReply(
                toolCall: $toolCalls[0],
                usage: $usage,
                toolCalls: $toolCalls,
            );
        }
        $result = implode("\n", $text);
        if (trim($result) === '') {
            throw new AiConnectionException('invalid_response');
        }

        return new AgentModelReply(text: $result, usage: $usage);
    }

    /**
     * @param list<array<string, mixed>> $messages
     * @return array{0: list<array<string, mixed>>, 1: list<array<string, mixed>>}
     */
    private function formatMessages(array $messages): array
    {
        $messages = MessageRoleNormalizer::normalize($messages);
        $system = [];
        $conversation = [];
        foreach ($messages as $message) {
            $role = $message['role'] ?? null;
            if ($role === 'assistant_tool_call' && ($message['call'] ?? null) instanceof ToolCall) {
                $call = $message['call'];
                $conversation[] = [
                    'role' => 'assistant',
                    'content' => [[
                        'type' => 'tool_use',
                        'id' => $call->callId,
                        'name' => $call->name,
                        'input' => $call->arguments === [] ? (object) [] : $call->arguments,
                    ]],
                ];
                continue;
            }
            if ($role === 'tool_result' && ($message['result'] ?? null) instanceof ToolResult) {
                $result = $message['result'];
                $conversation[] = [
                    'role' => 'user',
                    'content' => [[
                        'type' => 'tool_result',
                        'tool_use_id' => $result->callId,
                        'content' => $result->outputJson(),
                    ]],
                ];
                continue;
            }
            $content = is_string($message['content']) ? [['type' => 'text', 'text' => $message['content']]]
                : array_map(static function (array $part): array {
                    if ($part['type'] === 'text') {
                        return ['type' => 'text', 'text' => $part['text']];
                    }
                    if ($part['type'] !== 'image_url') {
                        throw new AiConnectionException('invalid_response');
                    }
                    $image = InlineImage::parse($part['image_url']['url']);
                    return ['type' => 'image', 'source' => ['type' => 'base64', 'media_type' => $image['mime_type'], 'data' => $image['data']]];
                }, $message['content']);
            if (in_array($role, ['system', 'developer'], true)) {
                foreach ($content as $block) {
                    if ($block['type'] !== 'text') {
                        throw new AiConnectionException('invalid_response');
                    }
                    $system[] = $block;
                }
            } elseif (in_array($role, ['user', 'assistant'], true)) {
                $conversation[] = ['role' => $role, 'content' => $content];
            } else {
                throw new AiConnectionException('invalid_response');
            }
        }

        return [$system, MessageRoleNormalizer::mergeTurnBlocks($conversation, 'content')];
    }

    private function reply(array $messages, ?string $model, bool $web): \App\Dto\AI\AiReply
    {
        $messages = MessageRoleNormalizer::normalize($messages);
        $system = [];
        $conversation = [];
        foreach ($messages as $message) {
            $content = is_string($message['content']) ? [['type' => 'text', 'text' => $message['content']]]
                : array_map(static function (array $part): array {
                    if ($part['type'] === 'text') {
                        return ['type' => 'text', 'text' => $part['text']];
                    }
                    if ($part['type'] !== 'image_url') {
                        throw new AiConnectionException('invalid_response');
                    }
                    $image = InlineImage::parse($part['image_url']['url']);
                    return ['type' => 'image', 'source' => ['type' => 'base64', 'media_type' => $image['mime_type'], 'data' => $image['data']]];
                }, $message['content']);
            if (in_array($message['role'], ['system', 'developer'], true)) {
                foreach ($content as $block) {
                    if ($block['type'] !== 'text') {
                        throw new AiConnectionException('invalid_response');
                    }
                    $system[] = $block;
                }
            } elseif (in_array($message['role'], ['user', 'assistant'], true)) {
                $conversation[] = ['role' => $message['role'], 'content' => $content];
            } else {
                throw new AiConnectionException('invalid_response');
            }
        }
        $conversation = MessageRoleNormalizer::mergeTurnBlocks($conversation, 'content');
        $body = $this->transport->request('POST', 'messages', [
            'model' => $model ?? throw new AiConnectionException('model_unavailable'),
            'max_tokens' => 16384, 'messages' => $conversation,
            ...($system !== [] ? ['system' => $system] : []),
            ...($web ? ['tools' => array_map(static fn (array $tool): array => ['name' => $tool['name'], 'description' => $tool['description'], 'input_schema' => $tool['parameters']], WebTools::definitions()), 'tool_choice' => ['type' => 'auto', 'disable_parallel_tool_use' => true]] : []),
        ]);
        if (isset($body['error'])) {
            throw new AiConnectionException('invalid_response');
        }
        $usage = is_array($body['usage'] ?? null) ? $body['usage'] : null;
        $text = [];
        foreach ($body['content'] ?? [] as $part) {
            if ($web && ($part['type'] ?? '') === 'tool_use') {
                return new \App\Dto\AI\AiReply('', webRequest: WebTools::request($part['name'] ?? '', $part['input'] ?? null), usage: $usage);
            }
            if (($part['type'] ?? '') === 'text' && is_string($part['text'] ?? null)) {
                $text[] = $part['text'];
            }
        }
        $result = implode("\n", $text);
        if (trim($result) === '' || isset($body['error'])) {
            throw new AiConnectionException('invalid_response');
        }
        return new \App\Dto\AI\AiReply($result, usage: $usage);
    }
}
