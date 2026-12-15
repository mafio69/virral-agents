<?php

declare(strict_types=1);

namespace App\Infrastructure\AI;

use App\Dto\Agent\AgentModelReply;
use App\Dto\Agent\ToolCall;
use App\Dto\Agent\ToolResult;
use App\Exception\AiConnectionException;
use App\Infrastructure\Tools\ToolRegistry;

final class OpenAiProvider implements ChatProviderInterface, WebToolClientInterface, AgentToolClientInterface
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
        return 'openai';
    }
    public function name(): string
    {
        return 'OpenAI';
    }

    public function listModels(): array
    {
        if ($this->models !== null) {
            return $this->models;
        }
        $data = $this->transport->request('GET', 'models')['data'] ?? null;
        if (!is_array($data) || !array_is_list($data)) {
            throw new AiConnectionException('invalid_response');
        }
        $models = [];
        foreach ($data as $entry) {
            $id = is_array($entry) ? ($entry['id'] ?? null) : null;
            if (!is_string($id) || !preg_match('/^[a-zA-Z0-9._-]{1,150}$/D', $id)) {
                continue;
            }
            // Responses supports current GPT and reasoning families, not media-only APIs.
            if (!preg_match('/^(?:gpt-(?:4o|4\.1|[5-9])|o[134](?:-|$))/', $id)
                || preg_match('/image|audio|realtime|transcrib|tts|search|deep-research|embedding/', $id)) {
                continue;
            }
            $models[$id] = ['id' => $id, 'name' => $id, 'supports_images' => str_starts_with($id, 'gpt-')];
        }
        ksort($models);
        return $this->models = array_values($models);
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
        $messages = MessageRoleNormalizer::normalize($messages);
        $hasTools = !$tools->isEmpty();
        $input = [];
        foreach ($messages as $message) {
            $role = $message['role'] ?? null;
            if ($role === 'assistant_tool_call' && ($message['call'] ?? null) instanceof ToolCall) {
                $call = $message['call'];
                $reasoningItems = $call->metadata['reasoning_items'] ?? null;
                if (is_array($reasoningItems)) {
                    foreach ($reasoningItems as $reasoningItem) {
                        if (is_array($reasoningItem) && ($reasoningItem['type'] ?? null) === 'reasoning') {
                            $input[] = $reasoningItem;
                        }
                    }
                }
                $input[] = [
                    'type' => 'function_call',
                    'call_id' => $call->callId,
                    'name' => $call->name,
                    'arguments' => (string) json_encode(
                        $call->arguments === [] ? (object) [] : $call->arguments,
                        JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES,
                    ),
                ];
                continue;
            }
            if ($role === 'tool_result' && ($message['result'] ?? null) instanceof ToolResult) {
                $result = $message['result'];
                $input[] = [
                    'type' => 'function_call_output',
                    'call_id' => $result->callId,
                    'output' => $result->outputJson(),
                ];
                continue;
            }
            $content = $message['content'];
            if (is_array($content)) {
                $content = array_map(static fn (array $part): array => match ($part['type']) {
                    'text' => ['type' => 'input_text', 'text' => $part['text']],
                    'image_url' => ['type' => 'input_image', 'image_url' => $part['image_url']['url']],
                    default => throw new AiConnectionException('invalid_response'),
                }, $content);
            }
            $input[] = ['role' => $role, 'content' => $content];
        }
        $body = $this->transport->request('POST', 'responses', [
            'model' => $model,
            'input' => $input,
            'store' => false,
            'include' => ['reasoning.encrypted_content'],
            'max_output_tokens' => 16384,
            ...($hasTools ? ['tools' => $tools->responses(), 'parallel_tool_calls' => true] : []),
        ]);
        if (isset($body['error'])) {
            throw new AiConnectionException('invalid_response');
        }
        $usage = is_array($body['usage'] ?? null) ? $body['usage'] : null;
        $text = [];
        $reasoningItems = [];
        $toolCalls = [];
        $refusalSeen = false;
        foreach ($body['output'] ?? [] as $item) {
            if (!is_array($item)) {
                continue;
            }
            if (($item['type'] ?? '') === 'reasoning') {
                $reasoningItems[] = $item;
                continue;
            }
            if ($hasTools && ($item['type'] ?? '') === 'function_call') {
                $metadata = ($toolCalls === [] && $reasoningItems !== []) ? ['reasoning_items' => $reasoningItems] : [];
                $toolCalls[] = ToolCallParser::parse($tools, $item['call_id'] ?? $item['id'] ?? null, $item['name'] ?? null, $item['arguments'] ?? null, $metadata);
                continue;
            }
            if (($item['type'] ?? '') !== 'message') {
                continue;
            }
            foreach ($item['content'] ?? [] as $part) {
                if (($part['type'] ?? '') === 'output_text' && is_string($part['text'] ?? null)) {
                    $text[] = $part['text'];
                }
                if (($part['type'] ?? '') === 'refusal') {
                    $refusalSeen = true;
                }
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
            if ($refusalSeen) {
                throw new AiConnectionException('content_blocked');
            }
            if (($body['status'] ?? null) === 'incomplete' && ($body['incomplete_details']['reason'] ?? null) === 'max_output_tokens') {
                throw new AiConnectionException('output_limit');
            }
            throw new AiConnectionException('invalid_response');
        }

        return new AgentModelReply(text: $result, usage: $usage);
    }

    private function reply(array $messages, ?string $model, bool $web): \App\Dto\AI\AiReply
    {
        $messages = MessageRoleNormalizer::normalize($messages);
        $input = [];
        foreach ($messages as $message) {
            $content = $message['content'];
            if (is_array($content)) {
                $content = array_map(static fn (array $part): array => match ($part['type']) {
                    'text' => ['type' => 'input_text', 'text' => $part['text']],
                    'image_url' => ['type' => 'input_image', 'image_url' => $part['image_url']['url']],
                    default => throw new AiConnectionException('invalid_response'),
                }, $content);
            }
            $input[] = ['role' => $message['role'], 'content' => $content];
        }
        $body = $this->transport->request('POST', 'responses', [
            'model' => $model ?? throw new AiConnectionException('model_unavailable'),
            'input' => $input, 'store' => false, 'max_output_tokens' => 16384,
            ...($web ? ['tools' => array_map(static fn (array $tool): array => ['type' => 'function', ...$tool], WebTools::definitions()), 'parallel_tool_calls' => false] : []),
        ]);
        if (isset($body['error'])) {
            throw new AiConnectionException('invalid_response');
        }
        $usage = is_array($body['usage'] ?? null) ? $body['usage'] : null;
        $text = [];
        $refusalSeen = false;
        foreach ($body['output'] ?? [] as $item) {
            if ($web && ($item['type'] ?? '') === 'function_call') {
                return new \App\Dto\AI\AiReply('', webRequest: WebTools::request($item['name'] ?? '', $item['arguments'] ?? null), usage: $usage);
            }
            if (($item['type'] ?? '') !== 'message') {
                continue;
            }
            foreach ($item['content'] ?? [] as $part) {
                if (($part['type'] ?? '') === 'output_text' && is_string($part['text'] ?? null)) {
                    $text[] = $part['text'];
                }
                if (($part['type'] ?? '') === 'refusal') {
                    $refusalSeen = true;
                }
            }
        }
        $result = implode("\n", $text);
        if (trim($result) === '' || isset($body['error'])) {
            if ($refusalSeen) {
                throw new AiConnectionException('content_blocked');
            }
            if (($body['status'] ?? null) === 'incomplete' && ($body['incomplete_details']['reason'] ?? null) === 'max_output_tokens') {
                throw new AiConnectionException('output_limit');
            }
            throw new AiConnectionException('invalid_response');
        }
        return new \App\Dto\AI\AiReply($result, usage: $usage);
    }
}
