<?php

declare(strict_types=1);

namespace App\Infrastructure\Mail;

use RuntimeException;

/**
 * Minimal dependency-free IMAP-over-TLS strictly READ-ONLY client (EXAMINE INBOX + BODY.PEEK).
 * Designed for Gmail with Google App Password; never sends, deletes, or marks messages as read.
 */
final class ImapReadOnlyClient implements MailReaderInterface
{
    private const MAX_BODY_CHARS = 4000;

    /** @var resource|null */
    private $socket = null;
    private int $existsCount = 0;
    private int $tagSeq = 0;

    public function __construct(
        private readonly string $host,
        private readonly int $port,
        private readonly string $user,
        private readonly string $password,
        private readonly int $timeoutSeconds = 10,
    ) {
    }

    public function __destruct()
    {
        if (is_resource($this->socket)) {
            $this->disconnect($this->socket);
            $this->socket = null;
        }
    }

    public function isConfigured(): bool
    {
        return trim($this->host) !== '' && $this->port > 0 && trim($this->user) !== '' && trim($this->password) !== '';
    }

    public function listRecent(int $limit = 10, bool $unreadOnly = false): array
    {
        $safeLimit = max(1, min(30, $limit));
        $socket = $this->ensureConnected();
        $headerSpec = 'BODY.PEEK[HEADER.FIELDS (FROM SUBJECT DATE LIST-UNSUBSCRIBE AUTO-SUBMITTED PRECEDENCE)]';

        if (!$unreadOnly) {
            if ($this->existsCount <= 0) {
                return [];
            }
            $start = max(1, $this->existsCount - $safeLimit + 1);
            $range = sprintf('%d:%d', $start, $this->existsCount);
            try {
                $fetchLines = $this->command($socket, $this->nextTag(), sprintf('FETCH %s (UID X-GM-LABELS %s)', $range, $headerSpec));
            } catch (RuntimeException) {
                $fetchLines = $this->command($socket, $this->nextTag(), sprintf('FETCH %s (UID %s)', $range, $headerSpec));
            }

            return array_slice(self::parseBatchFetchMessages($fetchLines), 0, $safeLimit);
        }

        $searchLines = $this->command($socket, $this->nextTag(), 'UID SEARCH UNSEEN');
        $uids = $this->parseSearchUids($searchLines);
        if ($uids === []) {
            return [];
        }

        rsort($uids);
        $selected = array_slice($uids, 0, $safeLimit);
        $uidSet = implode(',', $selected);
        try {
            $fetchLines = $this->command($socket, $this->nextTag(), sprintf('UID FETCH %s (UID X-GM-LABELS %s)', $uidSet, $headerSpec));
        } catch (RuntimeException) {
            $fetchLines = $this->command($socket, $this->nextTag(), sprintf('UID FETCH %s (UID %s)', $uidSet, $headerSpec));
        }

        return array_slice(self::parseBatchFetchMessages($fetchLines), 0, $safeLimit);
    }

    public function readByUid(int $uid): ?array
    {
        if ($uid <= 0) {
            return null;
        }
        $socket = $this->ensureConnected();
        $headerLines = $this->command($socket, $this->nextTag(), sprintf('UID FETCH %d (BODY.PEEK[HEADER.FIELDS (FROM SUBJECT DATE CONTENT-TYPE CONTENT-TRANSFER-ENCODING)])', $uid));
        $rawHeaders = $this->extractLiteralPayload($headerLines);
        if (trim($rawHeaders) === '') {
            return null;
        }
        $headers = self::parseHeaderFields($rawHeaders);

        $bodyLines = $this->command($socket, $this->nextTag(), sprintf('UID FETCH %d (BODY.PEEK[TEXT])', $uid));
        $rawBody = $this->extractLiteralPayload($bodyLines);
        $cleanBody = self::extractReadableText($rawBody, $headers['content-type'], $headers['content-transfer-encoding']);

        return [
            'uid' => $uid,
            'from' => $headers['from'],
            'subject' => $headers['subject'],
            'date' => $headers['date'],
            'body' => $cleanBody,
        ];
    }

    /**
     * Parses a multi-message IMAP FETCH/UID FETCH response into normalized header summaries,
     * sorted newest-first by UID.
     *
     * @param list<string> $lines
     * @return list<array{uid: int, from: string, subject: string, date: string, labels: list<string>, list_unsubscribe: bool, auto_submitted: string, precedence: string}>
     */
    public static function parseBatchFetchMessages(array $lines): array
    {
        $chunks = [];
        $current = [];
        foreach ($lines as $line) {
            if (preg_match('/^\*\s+\d+\s+FETCH\b/i', $line) === 1) {
                if ($current !== []) {
                    $chunks[] = $current;
                }
                $current = [$line];
                continue;
            }
            if ($current !== []) {
                $current[] = $line;
            }
        }
        if ($current !== []) {
            $chunks[] = $current;
        }

        $results = [];
        foreach ($chunks as $chunk) {
            $firstLine = $chunk[0] ?? '';
            $uid = 0;
            if (preg_match('/\bUID\s+(\d+)\b/i', $firstLine, $m) === 1) {
                $uid = (int) $m[1];
            }
            if ($uid <= 0) {
                foreach ($chunk as $cLine) {
                    if (preg_match('/\bUID\s+(\d+)\b/i', $cLine, $m) === 1) {
                        $uid = (int) $m[1];
                        break;
                    }
                }
            }
            if ($uid <= 0) {
                continue;
            }
            $rawHeaders = self::extractLiteralPayloadStatic($chunk);
            $headers = self::parseHeaderFields($rawHeaders);
            $results[] = [
                'uid' => $uid,
                'from' => $headers['from'],
                'subject' => $headers['subject'],
                'date' => $headers['date'],
                'labels' => self::parseGmailLabels($chunk),
                'list_unsubscribe' => $headers['list-unsubscribe'] !== '',
                'auto_submitted' => $headers['auto-submitted'],
                'precedence' => $headers['precedence'],
            ];
        }

        usort($results, static fn (array $a, array $b): int => $b['uid'] <=> $a['uid']);

        return $results;
    }

    /** @param list<string> $lines */
    private static function extractLiteralPayloadStatic(array $lines): string
    {
        $payload = [];
        $capturing = false;
        foreach ($lines as $line) {
            if (!$capturing) {
                if (preg_match('/\{\d+\}\r?\n?$/', $line) === 1) {
                    $capturing = true;
                }
                continue;
            }
            if (trim($line) === ')') {
                break;
            }
            $payload[] = $line;
        }

        return implode('', $payload);
    }

    private function nextTag(): string
    {
        $this->tagSeq++;

        return 'T'.$this->tagSeq;
    }

    /** @return resource */
    private function ensureConnected()
    {
        if (is_resource($this->socket) && !feof($this->socket)) {
            return $this->socket;
        }
        $this->socket = $this->connectAndExamine();

        return $this->socket;
    }

    /**
     * @return resource
     */
    private function connectAndExamine()
    {
        if (!$this->isConfigured()) {
            throw new RuntimeException('missing_configuration');
        }

        $context = stream_context_create([
            'ssl' => [
                'verify_peer' => true,
                'verify_peer_name' => true,
            ],
        ]);

        $address = sprintf('tls://%s:%d', trim($this->host), $this->port);
        $socket = @stream_socket_client($address, $errno, $errstr, $this->timeoutSeconds, STREAM_CLIENT_CONNECT, $context);
        if (!is_resource($socket)) {
            throw new RuntimeException('connection_failed');
        }
        stream_set_timeout($socket, $this->timeoutSeconds);

        $greeting = fgets($socket);
        if (!is_string($greeting) || !str_contains($greeting, 'OK')) {
            fclose($socket);
            throw new RuntimeException('connection_failed');
        }

        $normalizedPassword = preg_replace('/\s+/', '', $this->password) ?? $this->password;
        $loginResp = $this->command($socket, $this->nextTag(), sprintf('LOGIN %s %s', self::quote($this->user), self::quote($normalizedPassword)), failCode: 'unauthorized');
        if ($loginResp === []) {
            fclose($socket);
            throw new RuntimeException('unauthorized');
        }

        // EXAMINE opens INBOX in strict read-only mode on the IMAP server.
        $examineLines = $this->command($socket, $this->nextTag(), 'EXAMINE INBOX');
        $this->existsCount = 0;
        foreach ($examineLines as $line) {
            if (preg_match('/^\*\s+(\d+)\s+EXISTS\b/i', trim($line), $m) === 1) {
                $this->existsCount = (int) $m[1];
                break;
            }
        }

        return $socket;
    }

    /**
     * @param resource $socket
     * @return list<string>
     */
    private function command($socket, string $tag, string $cmd, string $failCode = 'upstream_error'): array
    {
        fwrite($socket, $tag.' '.$cmd."\r\n");
        $lines = [];
        $maxLines = 2000;

        for ($i = 0; $i < $maxLines; $i++) {
            $line = fgets($socket);
            if ($line === false) {
                throw new RuntimeException('connection_failed');
            }
            $lines[] = $line;

            // Read IMAP literal octets `{N}\r\n` completely so embedded lines do not confuse tag matching.
            if (preg_match('/\{(\d+)\}\r?\n$/', $line, $m)) {
                $remaining = (int) $m[1];
                $literal = '';
                while ($remaining > 0) {
                    $chunk = fread($socket, min(8192, $remaining));
                    if ($chunk === false || $chunk === '') {
                        throw new RuntimeException('connection_failed');
                    }
                    $literal .= $chunk;
                    $remaining -= strlen($chunk);
                }
                $lines[] = $literal;
                continue;
            }

            if (str_starts_with($line, $tag.' ')) {
                if (!str_starts_with($line, $tag.' OK')) {
                    throw new RuntimeException($failCode);
                }

                return $lines;
            }
        }

        throw new RuntimeException('upstream_error');
    }

    /**
     * @param resource $socket
     */
    private function disconnect($socket): void
    {
        @fwrite($socket, "Z999 LOGOUT\r\n");
        @fclose($socket);
    }

    /**
     * @param list<string> $lines
     * @return list<int>
     */
    private function parseSearchUids(array $lines): array
    {
        $uids = [];
        foreach ($lines as $line) {
            if (preg_match('/^\* SEARCH\s+(.+)$/i', trim($line), $m)) {
                foreach (preg_split('/\s+/', trim($m[1])) ?: [] as $token) {
                    if (ctype_digit($token)) {
                        $uids[] = (int) $token;
                    }
                }
            }
        }

        return $uids;
    }

    /**
     * @param list<string> $lines
     */
    private function extractLiteralPayload(array $lines): string
    {
        $count = count($lines);
        for ($i = 0; $i < $count - 1; $i++) {
            if (preg_match('/\{\d+\}\r?\n$/', $lines[$i])) {
                return $lines[$i + 1];
            }
        }

        return '';
    }

    /**
     * Parses Gmail IMAP `X-GM-LABELS (...)` response tokens into clean label strings.
     *
     * @param list<string> $lines
     * @return list<string>
     */
    public static function parseGmailLabels(array $lines): array
    {
        foreach ($lines as $line) {
            if (!preg_match('/X-GM-LABELS\s+\(([^)]*)\)/i', $line, $m)) {
                continue;
            }
            $raw = trim($m[1]);
            if ($raw === '') {
                return [];
            }
            preg_match_all('/"((?:\\\\.|[^"\\\\])*)"|([^\s]+)/', $raw, $matches);
            $labels = [];
            foreach ($matches[0] as $i => $full) {
                $rawToken = $matches[1][$i] !== '' ? $matches[1][$i] : $matches[2][$i];
                if (str_starts_with($rawToken, '\\')) {
                    continue;
                }
                $token = $matches[1][$i] !== '' ? stripcslashes($rawToken) : $rawToken;
                $cleaned = trim($token, " \t\"'");
                if ($cleaned !== '' && !str_starts_with($cleaned, '\\')) {
                    $labels[] = $cleaned;
                }
            }

            return array_values(array_unique($labels));
        }

        return [];
    }

    /**
     * @return array{from: string, subject: string, date: string, content-type: string, content-transfer-encoding: string, list-unsubscribe: string, auto-submitted: string, precedence: string}
     */
    public static function parseHeaderFields(string $rawHeaders): array
    {
        $normalized = str_replace(["\r\n", "\r"], "\n", $rawHeaders);
        $unfolded = preg_replace('/\n[ \t]+/', ' ', $normalized) ?? $normalized;
        $map = [
            'from' => '',
            'subject' => '(brak tematu)',
            'date' => '',
            'content-type' => 'text/plain',
            'content-transfer-encoding' => '',
            'list-unsubscribe' => '',
            'auto-submitted' => '',
            'precedence' => '',
        ];

        foreach (explode("\n", $unfolded) as $line) {
            if (!str_contains($line, ':')) {
                continue;
            }
            [$key, $value] = explode(':', $line, 2);
            $lower = strtolower(trim($key));
            if (array_key_exists($lower, $map)) {
                $decoded = self::decodeMimeHeader(trim($value));
                if ($decoded !== '') {
                    $map[$lower] = $decoded;
                }
            }
        }

        return $map;
    }

    public static function extractReadableText(string $rawBody, string $contentType, string $encoding): string
    {
        $text = $rawBody;
        if (preg_match('/boundary="?([^";\s]+)"?/i', $contentType, $m)) {
            $boundary = '--'.$m[1];
            $parts = explode($boundary, $rawBody);
            $plainPart = null;
            $htmlPart = null;
            foreach ($parts as $part) {
                if (trim($part) === '' || str_starts_with(trim($part), '--')) {
                    continue;
                }
                $split = preg_split("/\r?\n\r?\n/", $part, 2);
                if (!is_array($split) || count($split) < 2) {
                    continue;
                }
                $partHeaders = self::parseHeaderFields($split[0]);
                $partContent = self::decodeTransferEncoding($split[1], $partHeaders['content-transfer-encoding']);
                if (stripos($partHeaders['content-type'], 'text/plain') !== false && $plainPart === null) {
                    $plainPart = $partContent;
                } elseif (stripos($partHeaders['content-type'], 'text/html') !== false && $htmlPart === null) {
                    $htmlPart = $partContent;
                }
            }
            if ($plainPart !== null) {
                $text = $plainPart;
            } elseif ($htmlPart !== null) {
                $text = self::stripHtml($htmlPart);
            }
        } else {
            $text = self::decodeTransferEncoding($rawBody, $encoding);
            if (stripos($contentType, 'text/html') !== false) {
                $text = self::stripHtml($text);
            }
        }

        $text = preg_replace('/[ \t]+/', ' ', str_replace(["\r\n", "\r"], "\n", $text)) ?? $text;
        $text = preg_replace("/\n{3,}/", "\n\n", trim($text)) ?? trim($text);
        if (mb_strlen($text) > self::MAX_BODY_CHARS) {
            $text = mb_substr($text, 0, self::MAX_BODY_CHARS).'…';
        }

        return $text;
    }

    private static function decodeTransferEncoding(string $content, string $encoding): string
    {
        $lower = strtolower(trim($encoding));
        if ($lower === 'base64') {
            $decoded = base64_decode($content, true);
            return is_string($decoded) ? $decoded : $content;
        }
        if ($lower === 'quoted-printable') {
            return quoted_printable_decode($content);
        }

        return $content;
    }

    private static function stripHtml(string $html): string
    {
        $noScripts = preg_replace('~<(script|style|head)\b[^>]*>.*?</\1>~is', '', $html) ?? $html;
        return html_entity_decode(strip_tags($noScripts), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }

    private static function decodeMimeHeader(string $value): string
    {
        if (function_exists('mb_decode_mimeheader')) {
            return mb_decode_mimeheader($value);
        }

        return $value;
    }

    private static function quote(string $value): string
    {
        return '"'.str_replace(['\\', '"'], ['\\\\', '\\"'], $value).'"';
    }
}
