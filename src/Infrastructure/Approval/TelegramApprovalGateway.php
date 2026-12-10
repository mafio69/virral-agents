<?php

declare(strict_types=1);

namespace App\Infrastructure\Approval;

use App\Service\AgentSecretRedactor;
use GuzzleHttp\Client;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\GuzzleException;
use Psr\Log\LoggerInterface;

/**
 * Outbound-only HTTPS Telegram approval gateway (getUpdates long-polling, zero open ports).
 * Enforces fixed owner TELEGRAM_CHAT_ID and automatic Deny after timeout (default 10 minutes).
 */
final readonly class TelegramApprovalGateway implements ApprovalGatewayInterface
{
    public const DEFAULT_BASE_URI = 'https://api.telegram.org/';
    public const DEFAULT_TIMEOUT_SECONDS = 600;

    private ClientInterface $httpClient;
    /** @var callable(): int */
    private mixed $clock;
    /** @var callable(int): void */
    private mixed $sleeper;

    /**
     * @param (callable(): int)|null $clock
     * @param (callable(int): void)|null $sleeper
     */
    public function __construct(
        private string $botToken,
        private string $ownerChatId,
        ?ClientInterface $httpClient = null,
        private string $baseUri = self::DEFAULT_BASE_URI,
        ?callable $clock = null,
        ?callable $sleeper = null,
        private ?LoggerInterface $logger = null,
    ) {
        $this->httpClient = $httpClient ?? new Client([
            'base_uri' => rtrim($this->baseUri, '/').'/',
            'timeout' => 35.0,
            'connect_timeout' => 10.0,
            'http_errors' => false,
        ]);
        $this->clock = $clock ?? static fn (): int => time();
        $this->sleeper = $sleeper ?? static function (int $seconds): void {
            if ($seconds > 0) {
                sleep($seconds);
            }
        };
    }

    public function isConfigured(): bool
    {
        return trim($this->botToken) !== '' && trim($this->ownerChatId) !== '';
    }

    public function requestDecision(
        int $approvalId,
        string $toolName,
        string $risk,
        array $arguments,
        int $timeoutSeconds = self::DEFAULT_TIMEOUT_SECONDS,
    ): string {
        if (!$this->isConfigured()) {
            $this->logger?->warning('Telegram approval gateway not configured; defaulting to Deny.');
            return self::DECISION_DENY;
        }

        $safeTimeout = max(1, $timeoutSeconds);
        $offset = $this->drainPendingOffset();
        $allowData = sprintf('agent_approve:%d:allow', $approvalId);
        $denyData = sprintf('agent_approve:%d:deny', $approvalId);

        $sent = $this->callTelegram('sendMessage', [
            'chat_id' => $this->ownerChatId,
            'text' => $this->formatPrompt($approvalId, $toolName, $risk, $arguments, $safeTimeout),
            'reply_markup' => [
                'inline_keyboard' => [
                    [
                        ['text' => 'Zezwól (Allow)', 'callback_data' => $allowData],
                        ['text' => 'Odrzuć (Deny)', 'callback_data' => $denyData],
                    ],
                ],
            ],
        ]);

        if ($sent === null) {
            $this->logger?->warning('Telegram sendMessage failed; defaulting to Deny.', ['approval_id' => $approvalId]);
            return self::DECISION_DENY;
        }

        $deadline = ($this->clock)() + $safeTimeout;
        while (($now = ($this->clock)()) < $deadline) {
            $remaining = max(1, $deadline - $now);
            $pollTimeout = min(25, $remaining);
            $payload = [
                'timeout' => $pollTimeout,
                'allowed_updates' => ['callback_query'],
            ];
            if ($offset !== null) {
                $payload['offset'] = $offset;
            }

            $updates = $this->callTelegram('getUpdates', $payload);
            if (is_array($updates)) {
                foreach ($updates as $update) {
                    if (!is_array($update)) {
                        continue;
                    }
                    $updateId = (int) ($update['update_id'] ?? 0);
                    if ($updateId > 0) {
                        $offset = $offset === null ? ($updateId + 1) : max($offset, $updateId + 1);
                    }

                    $callback = $update['callback_query'] ?? null;
                    if (!is_array($callback)) {
                        continue;
                    }

                    $data = is_string($callback['data'] ?? null) ? $callback['data'] : '';
                    if ($data !== $allowData && $data !== $denyData) {
                        continue;
                    }

                    $callbackId = is_string($callback['id'] ?? null) ? $callback['id'] : '';
                    $senderChatId = $this->extractSenderChatId($callback);

                    if (!hash_equals(trim($this->ownerChatId), $senderChatId)) {
                        $this->logger?->warning('Rejected Telegram approval callback from unauthorized chat_id.', [
                            'approval_id' => $approvalId,
                        ]);
                        if ($callbackId !== '') {
                            $this->callTelegram('answerCallbackQuery', [
                                'callback_query_id' => $callbackId,
                                'text' => 'Brak uprawnień do zatwierdzania akcji.',
                                'show_alert' => true,
                            ]);
                        }
                        continue;
                    }

                    $isAllow = ($data === $allowData);
                    if ($callbackId !== '') {
                        $this->callTelegram('answerCallbackQuery', [
                            'callback_query_id' => $callbackId,
                            'text' => $isAllow ? 'Zatwierdzono (Allow).' : 'Odrzucono (Deny).',
                        ]);
                    }

                    return $isAllow ? self::DECISION_ALLOW : self::DECISION_DENY;
                }
            }

            if (($this->clock)() < $deadline) {
                ($this->sleeper)(1);
            }
        }

        $this->logger?->info('Telegram approval timed out; automatically denying.', [
            'approval_id' => $approvalId,
            'timeout_seconds' => $safeTimeout,
        ]);

        return self::DECISION_DENY;
    }

    private function drainPendingOffset(): ?int
    {
        $updates = $this->callTelegram('getUpdates', [
            'timeout' => 0,
            'limit' => 100,
            'allowed_updates' => ['callback_query'],
        ]);
        if (!is_array($updates) || $updates === []) {
            return null;
        }

        $maxId = 0;
        foreach ($updates as $update) {
            if (is_array($update)) {
                $id = (int) ($update['update_id'] ?? 0);
                if ($id > $maxId) {
                    $maxId = $id;
                }
            }
        }

        return $maxId > 0 ? ($maxId + 1) : null;
    }

    /**
     * @param array<string, mixed> $arguments
     */
    private function formatPrompt(
        int $approvalId,
        string $toolName,
        string $risk,
        array $arguments,
        int $timeoutSeconds,
    ): string {
        $safeArgs = AgentSecretRedactor::redact($arguments);
        $lines = [
            sprintf('Virral Agents — wymagana zgoda (#%d)', $approvalId),
            sprintf('Narzędzie: %s [%s]', $toolName, strtoupper($risk)),
            sprintf('Ważność: %d min (po czasie automatyczne Deny)', max(1, (int) ceil($timeoutSeconds / 60))),
        ];

        if ($safeArgs !== []) {
            $lines[] = 'Parametry:';
            foreach ($safeArgs as $key => $value) {
                $rendered = is_string($value)
                    ? $value
                    : (string) json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                $lines[] = sprintf('- %s: %s', (string) $key, $rendered);
            }
        }

        return implode("\n", $lines);
    }

    /**
     * @param array<string, mixed> $callback
     */
    private function extractSenderChatId(array $callback): string
    {
        if (isset($callback['message']['chat']['id'])) {
            return (string) $callback['message']['chat']['id'];
        }
        if (isset($callback['from']['id'])) {
            return (string) $callback['from']['id'];
        }

        return '';
    }

    /**
     * @param array<string, mixed> $payload
     * @return mixed
     */
    private function callTelegram(string $method, array $payload): mixed
    {
        $path = 'bot'.trim($this->botToken).'/'.$method;

        try {
            $response = $this->httpClient->request('POST', $path, [
                'headers' => [
                    'Accept' => 'application/json',
                    'Content-Type' => 'application/json',
                ],
                'json' => $payload,
            ]);
        } catch (GuzzleException) {
            return null;
        }

        if ($response->getStatusCode() < 200 || $response->getStatusCode() >= 300) {
            return null;
        }

        $decoded = json_decode((string) $response->getBody(), true);
        if (!is_array($decoded) || ($decoded['ok'] ?? false) !== true) {
            return null;
        }

        return $decoded['result'] ?? true;
    }
}
