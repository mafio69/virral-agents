<?php

declare(strict_types=1);

namespace App\Infrastructure\AI;

use App\Dto\Agent\AgentModelReply;
use App\Dto\Agent\ToolCall;
use App\Dto\Agent\ToolResult;
use App\Exception\AiConnectionException;
use App\Infrastructure\Tools\ToolRegistry;

final class GeminiProvider implements ChatProviderInterface, MultimodalClientInterface, WebToolClientInterface, AgentToolClientInterface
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
        return 'google';
    }
    public function name(): string
    {
        return 'Google / Gemini';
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
            $body = $this->transport->request('GET', 'models', query: ['pageSize' => 100, ...($cursor !== null ? ['pageToken' => $cursor] : [])]);
            $data = $body['models'] ?? null;
            if (!is_array($data) || !array_is_list($data)) {
                throw new AiConnectionException('invalid_response');
            }
            foreach ($data as $entry) {
                $name = is_array($entry) ? ($entry['name'] ?? null) : null;
                if (!is_string($name)) {
                    throw new AiConnectionException('invalid_response');
                }
                if (!preg_match('#^models/(gemini-[a-zA-Z0-9._-]{1,150})$#D', $name, $matches)) {
                    continue;
                }
                $methods = $entry['supportedGenerationMethods'] ?? [];
                if (!is_array($methods)) {
                    throw new AiConnectionException('invalid_response');
                }
                if (!in_array('generateContent', $methods, true) || preg_match('/audio|tts|robotics/', $matches[1])) {
                    continue;
                }
                $id = $matches[1];
                $imageOutput = self::generatesImages($id);
                if (str_contains($id, 'image') && !$imageOutput) {
                    continue;
                }
                $models[$id] = ['id' => $id, 'name' => is_string($entry['displayName'] ?? null) ? $entry['displayName'] : $id,
                    'supports_images' => true, 'generates_images' => $imageOutput];
            }
            $cursor = $body['nextPageToken'] ?? '';
            if ($cursor === '') {
                return $this->models = array_values($models);
            }
            if (!is_string($cursor) || strlen($cursor) > 2048 || isset($seen[$cursor])) {
                throw new AiConnectionException('invalid_response');
            }
            $seen[$cursor] = true;
        }
        throw new AiConnectionException('invalid_response');
    }

    public function generate(array $messages, ?string $model = null): string
    {
        return $this->generateReply($messages, $model)->text;
    }

    public static function generatesImages(string $model): bool
    {
        return preg_match('/^gemini-(?:2\.5-flash-image|3(?:\.1)?-(?:flash(?:-lite)?|pro)-image|nano-banana-2\.1)(?:-preview(?:-\d{2}-\d{2})?)?$/D', $model) === 1;
    }

    public function generateReply(array $messages, ?string $model = null): \App\Dto\AI\AiReply
    {
        return $this->reply($messages, $model, false);
    }

    public function generateWebReply(array $messages, string $model): \App\Dto\AI\AiReply
    {
        return $this->reply($messages, $model, !self::generatesImages($model));
    }

    public function generateWithToolCalls(array $messages, ToolRegistry $tools, string $model): AgentModelReply
    {
        if (!preg_match('/^gemini-[a-zA-Z0-9._-]{1,150}$/D', $model)) {
            throw new AiConnectionException('model_unavailable');
        }
        $messages = MessageRoleNormalizer::normalize($messages);
        $imageOutput = self::generatesImages($model);
        $hasTools = !$tools->isEmpty() && !$imageOutput;
        $contents = [];
        $system = [];
        $providerCallIds = [];
        $hasToolHistory = false;
        foreach ($messages as $message) {
            $role = $message['role'] ?? null;
            if ($role === 'assistant_tool_call' && ($message['call'] ?? null) instanceof ToolCall) {
                $hasToolHistory = true;
                $call = $message['call'];
                $fnCall = [
                    'name' => $call->name,
                    'args' => $call->arguments === [] ? (object) [] : $call->arguments,
                ];
                if (is_string($call->metadata['provider_call_id'] ?? null) && $call->metadata['provider_call_id'] !== '') {
                    $fnCall['id'] = $call->metadata['provider_call_id'];
                    $providerCallIds[$call->callId] = $call->metadata['provider_call_id'];
                }
                $modelParts = [];
                $thoughtParts = $call->metadata['thought_parts'] ?? null;
                if (is_array($thoughtParts)) {
                    foreach ($thoughtParts as $thoughtPart) {
                        if (is_array($thoughtPart)) {
                            $modelParts[] = $thoughtPart;
                        }
                    }
                }
                $part = ['functionCall' => $fnCall];
                if (is_string($call->metadata['thought_signature'] ?? null) && $call->metadata['thought_signature'] !== '') {
                    $part['thoughtSignature'] = $call->metadata['thought_signature'];
                }
                $modelParts[] = $part;
                $contents[] = [
                    'role' => 'model',
                    'parts' => $modelParts,
                ];
                continue;
            }
            if ($role === 'tool_result' && ($message['result'] ?? null) instanceof ToolResult) {
                $hasToolHistory = true;
                $result = $message['result'];
                $fnResponse = [
                    'name' => $result->name,
                    'response' => [
                        'status' => $result->status,
                        'data' => $result->output,
                    ],
                ];
                if (isset($providerCallIds[$result->callId])) {
                    $fnResponse['id'] = $providerCallIds[$result->callId];
                }
                $contents[] = [
                    'role' => 'user',
                    'parts' => [['functionResponse' => $fnResponse]],
                ];
                continue;
            }
            $parts = is_string($message['content']) ? [['text' => $message['content']]]
                : array_map(static function (array $part): array {
                    if ($part['type'] === 'text') {
                        return ['text' => $part['text']];
                    }
                    if ($part['type'] !== 'image_url') {
                        throw new AiConnectionException('invalid_response');
                    }
                    $image = InlineImage::parse($part['image_url']['url']);
                    return ['inlineData' => ['mimeType' => $image['mime_type'], 'data' => $image['data']]];
                }, $message['content']);
            if (in_array($role, ['system', 'developer'], true)) {
                foreach ($parts as $part) {
                    if (!isset($part['text'])) {
                        throw new AiConnectionException('invalid_response');
                    }
                    $system[] = $part;
                }
            } elseif (in_array($role, ['user', 'assistant'], true)) {
                $geminiRole = $role === 'assistant' ? 'model' : 'user';
                $lastIndex = count($contents) - 1;
                if ($geminiRole === 'user' && $lastIndex >= 0 && ($contents[$lastIndex]['role'] ?? null) === 'user') {
                    foreach ($parts as $p) {
                        $contents[$lastIndex]['parts'][] = $p;
                    }
                } else {
                    $contents[] = ['role' => $geminiRole, 'parts' => $parts];
                }
            } else {
                throw new AiConnectionException('invalid_response');
            }
        }
        $contents = MessageRoleNormalizer::mergeTurnBlocks($contents, 'parts');
        if ($imageOutput && !$tools->isEmpty()) {
            $system[] = ['text' => 'Uwaga: wybrany model generowania obrazów nie ma dostępu do narzędzi aplikacji (Kalendarz, Gmail, Todoist, Home Assistant). Generuj maksymalnie jeden obraz na odpowiedź i poinformuj użytkownika, jeśli pytanie wymaga narzędzi.'];
        }
        $declarations = array_map(static function (array $tool): array {
            unset($tool['parameters']['additionalProperties']);
            return $tool;
        }, $tools->definitions());
        $body = $this->transport->request('POST', 'models/'.$model.':generateContent', [
            'contents' => $contents,
            'generationConfig' => [
                'maxOutputTokens' => 16384,
                ...($imageOutput ? ['responseModalities' => ['TEXT', 'IMAGE']] : []),
            ],
            ...($system !== [] ? ['systemInstruction' => ['parts' => $system]] : []),
            ...($hasTools ? ['tools' => [['functionDeclarations' => $declarations]]] : []),
            ...(!$hasTools && $hasToolHistory ? ['toolConfig' => ['functionCallingConfig' => ['mode' => 'NONE']]] : []),
        ], maxResponseBytes: $imageOutput ? 12582912 : 4194304);
        if (isset($body['error'])) {
            throw new AiConnectionException('invalid_response');
        }
        if (isset($body['promptFeedback']['blockReason'])) {
            throw new AiConnectionException('content_blocked');
        }
        $candidate = $body['candidates'][0] ?? [];
        $finishReason = $candidate['finishReason'] ?? null;
        if (in_array($finishReason, ['SAFETY', 'PROHIBITED_CONTENT', 'RECITATION', 'BLOCKLIST', 'SPII'], true)) {
            throw new AiConnectionException('content_blocked');
        }
        if ($finishReason !== null && $finishReason !== 'STOP' && !(!$imageOutput && $finishReason === 'MAX_TOKENS')) {
            throw new AiConnectionException('invalid_response');
        }
        $usage = isset($body['usageMetadata']) && is_array($body['usageMetadata']) ? [
            'prompt_tokens' => $body['usageMetadata']['promptTokenCount'] ?? 0,
            'completion_tokens' => ($body['usageMetadata']['candidatesTokenCount'] ?? 0) + ($body['usageMetadata']['thoughtsTokenCount'] ?? 0),
        ] : null;
        $parts = $candidate['content']['parts'] ?? [];
        if (!is_array($parts) || !array_is_list($parts)) {
            throw new AiConnectionException('invalid_response');
        }
        $text = [];
        $images = [];
        $thoughtParts = [];
        $lastThoughtSignature = null;
        $toolCalls = [];
        foreach ($parts as $part) {
            if (!is_array($part)) {
                throw new AiConnectionException('invalid_response');
            }
            if (($part['thought'] ?? false) === true) {
                $thoughtParts[] = $part;
                if (is_string($part['thoughtSignature'] ?? null) && $part['thoughtSignature'] !== '') {
                    $lastThoughtSignature = $part['thoughtSignature'];
                }
                continue;
            }
            if ($hasTools && isset($part['functionCall'])) {
                if ($finishReason === 'MAX_TOKENS') {
                    throw new AiConnectionException('invalid_response');
                }
                $call = $part['functionCall'];
                $metadata = [];
                if ($toolCalls === [] && $thoughtParts !== []) {
                    $metadata['thought_parts'] = $thoughtParts;
                }
                $signature = is_string($part['thoughtSignature'] ?? null) && $part['thoughtSignature'] !== ''
                    ? $part['thoughtSignature']
                    : ($toolCalls === [] ? $lastThoughtSignature : null);
                if ($signature !== null) {
                    $metadata['thought_signature'] = $signature;
                }
                $providerCallId = is_string($call['id'] ?? null) && $call['id'] !== '' ? $call['id'] : null;
                if ($providerCallId !== null) {
                    $metadata['provider_call_id'] = $providerCallId;
                }
                $toolCalls[] = ToolCallParser::parse($tools, $providerCallId, $call['name'] ?? null, $call['args'] ?? null, $metadata);
                continue;
            }
            if (is_string($part['text'] ?? null)) {
                $text[] = $part['text'];
            }
            if (isset($part['inlineData'])) {
                $data = $part['inlineData'];
                if (!$imageOutput || !is_array($data) || !is_string($data['mimeType'] ?? null) || !is_string($data['data'] ?? null)) {
                    throw new AiConnectionException('invalid_response');
                }
                $images[] = 'data:'.$data['mimeType'].';base64,'.$data['data'];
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
        try {
            $images = (new \App\Service\ChatImageValidator(8388608))->validate($images);
        } catch (\App\Exception\ValidationException) {
            throw new AiConnectionException('invalid_response');
        }
        if (trim($result) === '' && $images === []) {
            $reason = $finishReason === 'MAX_TOKENS' ? 'output_limit' : 'invalid_response';
            throw new AiConnectionException($reason, [
                'finish_reason' => is_string($finishReason) ? $finishReason : null,
                'thoughts_tokens' => $body['usageMetadata']['thoughtsTokenCount'] ?? null,
                'output_tokens' => $body['usageMetadata']['candidatesTokenCount'] ?? null,
            ]);
        }

        return new AgentModelReply(text: $result, images: $images, usage: $usage);
    }

    private function reply(array $messages, ?string $model, bool $web): \App\Dto\AI\AiReply
    {
        if ($model === null || !preg_match('/^gemini-[a-zA-Z0-9._-]{1,150}$/D', $model)) {
            throw new AiConnectionException('model_unavailable');
        }
        $messages = MessageRoleNormalizer::normalize($messages);
        $contents = [];
        $system = [];
        foreach ($messages as $message) {
            $parts = is_string($message['content']) ? [['text' => $message['content']]]
                : array_map(static function (array $part): array {
                    if ($part['type'] === 'text') {
                        return ['text' => $part['text']];
                    }
                    if ($part['type'] !== 'image_url') {
                        throw new AiConnectionException('invalid_response');
                    }
                    $image = InlineImage::parse($part['image_url']['url']);
                    return ['inlineData' => ['mimeType' => $image['mime_type'], 'data' => $image['data']]];
                }, $message['content']);
            if (in_array($message['role'], ['system', 'developer'], true)) {
                foreach ($parts as $part) {
                    if (!isset($part['text'])) {
                        throw new AiConnectionException('invalid_response');
                    }
                    $system[] = $part;
                }
            } elseif (in_array($message['role'], ['user', 'assistant'], true)) {
                $contents[] = ['role' => $message['role'] === 'assistant' ? 'model' : 'user', 'parts' => $parts];
            } else {
                throw new AiConnectionException('invalid_response');
            }
        }
        $contents = MessageRoleNormalizer::mergeTurnBlocks($contents, 'parts');
        $imageOutput = self::generatesImages($model);
        $body = $this->transport->request('POST', 'models/'.$model.':generateContent', [
            'contents' => $contents, 'generationConfig' => ['maxOutputTokens' => 16384,
                ...($imageOutput ? ['responseModalities' => ['TEXT', 'IMAGE']] : [])],
            ...($system !== [] ? ['systemInstruction' => ['parts' => $system]] : []),
            ...($web ? ['tools' => [['functionDeclarations' => array_map(static function (array $tool): array {
                // Gemini Schema uses its OpenAPI subset; argument strictness is enforced locally.
                unset($tool['parameters']['additionalProperties']);
                return $tool;
            }, WebTools::definitions())]]] : []),
        ], maxResponseBytes: $imageOutput ? 12582912 : 4194304);
        if (isset($body['error'])) {
            throw new AiConnectionException('invalid_response');
        }
        if (isset($body['promptFeedback']['blockReason'])) {
            throw new AiConnectionException('content_blocked');
        }
        $candidateFinishReason = $body['candidates'][0]['finishReason'] ?? null;
        if (in_array($candidateFinishReason, ['SAFETY', 'PROHIBITED_CONTENT', 'RECITATION', 'BLOCKLIST', 'SPII'], true)) {
            throw new AiConnectionException('content_blocked');
        }
        $text = [];
        $images = [];
        $candidate = $body['candidates'][0] ?? [];
        $finishReason = $candidate['finishReason'] ?? null;
        // Thinking models spend output tokens on thoughts, so MAX_TOKENS can arrive with
        // usable text — keeping the partial answer beats dropping the whole reply.
        // Image output stays strict: a truncated image is a broken image.
        if ($finishReason !== null && $finishReason !== 'STOP'
            && !(!$imageOutput && $finishReason === 'MAX_TOKENS')) {
            throw new AiConnectionException('invalid_response');
        }
        $usage = isset($body['usageMetadata']) && is_array($body['usageMetadata']) ? [
            'prompt_tokens' => $body['usageMetadata']['promptTokenCount'] ?? 0,
            // Thoughts are billed output tokens too; record them together so usage is not undercounted.
            'completion_tokens' => ($body['usageMetadata']['candidatesTokenCount'] ?? 0) + ($body['usageMetadata']['thoughtsTokenCount'] ?? 0),
        ] : null;
        $parts = $candidate['content']['parts'] ?? [];
        if (!is_array($parts) || !array_is_list($parts)) {
            throw new AiConnectionException('invalid_response');
        }
        foreach ($parts as $part) {
            if (!is_array($part)) {
                throw new AiConnectionException('invalid_response');
            }
            if (($part['thought'] ?? false) === true) {
                continue;
            }
            if ($web && isset($part['functionCall'])) {
                // A MAX_TOKENS finish can truncate the call arguments; only a complete call may ask for consent.
                if ($finishReason === 'MAX_TOKENS') {
                    throw new AiConnectionException('invalid_response');
                }
                $call = $part['functionCall'];
                return new \App\Dto\AI\AiReply('', webRequest: WebTools::request($call['name'] ?? '', $call['args'] ?? null), usage: $usage);
            }
            if (is_string($part['text'] ?? null)) {
                $text[] = $part['text'];
            }
            if (isset($part['inlineData'])) {
                $data = $part['inlineData'];
                if (!$imageOutput || !is_array($data) || !is_string($data['mimeType'] ?? null) || !is_string($data['data'] ?? null)) {
                    throw new AiConnectionException('invalid_response');
                }
                $images[] = 'data:'.$data['mimeType'].';base64,'.$data['data'];
            }
        }
        $result = implode("\n", $text);
        try {
            $images = (new \App\Service\ChatImageValidator(8388608))->validate($images);
        } catch (\App\Exception\ValidationException) {
            throw new AiConnectionException('invalid_response');
        }
        if (trim($result) === '' && $images === []) {
            $reason = $finishReason === 'MAX_TOKENS' ? 'output_limit' : 'invalid_response';
            throw new AiConnectionException($reason, [
                'finish_reason' => is_string($finishReason) ? $finishReason : null,
                'thoughts_tokens' => $body['usageMetadata']['thoughtsTokenCount'] ?? null,
                'output_tokens' => $body['usageMetadata']['candidatesTokenCount'] ?? null,
            ]);
        }
        return new \App\Dto\AI\AiReply($result, $images, usage: $usage);
    }
}
