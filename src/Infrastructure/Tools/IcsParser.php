<?php

declare(strict_types=1);

namespace App\Infrastructure\Tools;

use DateTimeImmutable;
use DateTimeZone;

/**
 * Dependency-free RFC 5545 iCalendar (.ics) VEVENT parser for read-only calendar feeds.
 */
final class IcsParser
{
    /**
     * Parses VEVENT entries falling within [$windowStart, $windowEnd].
     *
     * @return list<array{summary: string, start: string, end: string|null, all_day: bool, location: string|null, description: string|null, start_ts: int}>
     */
    public static function parseEvents(
        string $icsContent,
        DateTimeImmutable $windowStart,
        DateTimeImmutable $windowEnd,
        string $defaultTimezone = 'Europe/Warsaw',
    ): array {
        $tz = new DateTimeZone($defaultTimezone);
        // Unfold RFC 5545 folded lines (CRLF/LF followed by a single space or horizontal tab).
        $normalized = str_replace(["\r\n", "\r"], "\n", $icsContent);
        $unfolded = preg_replace('/\n[ \t]/', '', $normalized) ?? $normalized;
        $lines = explode("\n", $unfolded);

        $events = [];
        $inEvent = false;
        $current = [];

        foreach ($lines as $line) {
            $trimmed = trim($line);
            if ($trimmed === 'BEGIN:VEVENT') {
                $inEvent = true;
                $current = [];
                continue;
            }
            if ($trimmed === 'END:VEVENT') {
                if ($inEvent) {
                    $event = self::buildEvent($current, $tz);
                    if ($event !== null) {
                        $startTs = $event['start_ts'];
                        if ($startTs >= $windowStart->getTimestamp() && $startTs <= $windowEnd->getTimestamp()) {
                            $events[] = $event;
                        }
                    }
                }
                $inEvent = false;
                $current = [];
                continue;
            }
            if (!$inEvent || !str_contains($line, ':')) {
                continue;
            }

            [$rawKey, $rawValue] = explode(':', $line, 2);
            $keyParts = explode(';', $rawKey);
            $name = strtoupper(trim($keyParts[0]));
            $params = array_slice($keyParts, 1);

            if (!isset($current[$name])) {
                $current[$name] = ['value' => $rawValue, 'params' => $params];
            }
        }

        usort($events, static fn (array $a, array $b): int => $a['start_ts'] <=> $b['start_ts']);

        return $events;
    }

    /**
     * @param array<string, array{value: string, params: list<string>}> $fields
     * @return array{summary: string, start: string, end: string|null, all_day: bool, location: string|null, description: string|null, start_ts: int}|null
     */
    private static function buildEvent(array $fields, DateTimeZone $defaultTz): ?array
    {
        if (!isset($fields['DTSTART'])) {
            return null;
        }
        $startInfo = self::parseDate($fields['DTSTART']['value'], $fields['DTSTART']['params'], $defaultTz);
        if ($startInfo === null) {
            return null;
        }

        $endStr = null;
        if (isset($fields['DTEND'])) {
            $endInfo = self::parseDate($fields['DTEND']['value'], $fields['DTEND']['params'], $defaultTz);
            if ($endInfo !== null) {
                $endStr = $endInfo['formatted'];
            }
        }

        $summary = isset($fields['SUMMARY']) ? self::unescape($fields['SUMMARY']['value']) : '(bez tytułu)';
        $location = isset($fields['LOCATION']) ? trim(self::unescape($fields['LOCATION']['value'])) : '';
        $description = isset($fields['DESCRIPTION']) ? trim(self::unescape($fields['DESCRIPTION']['value'])) : '';
        if (mb_strlen($description) > 400) {
            $description = mb_substr($description, 0, 400).'…';
        }

        return [
            'summary' => $summary !== '' ? $summary : '(bez tytułu)',
            'start' => $startInfo['formatted'],
            'end' => $endStr,
            'all_day' => $startInfo['all_day'],
            'location' => $location !== '' ? $location : null,
            'description' => $description !== '' ? $description : null,
            'start_ts' => $startInfo['ts'],
        ];
    }

    /**
     * @param list<string> $params
     * @return array{formatted: string, all_day: bool, ts: int}|null
     */
    private static function parseDate(string $value, array $params, DateTimeZone $defaultTz): ?array
    {
        $clean = trim($value);
        $tz = $defaultTz;
        foreach ($params as $param) {
            if (stripos($param, 'TZID=') === 0) {
                $tzName = trim(substr($param, 5), " \t\"'");
                try {
                    $tz = new DateTimeZone($tzName);
                } catch (\Throwable) {
                    $tz = $defaultTz;
                }
            }
        }

        if (preg_match('/^(\d{4})(\d{2})(\d{2})$/', $clean, $m)) {
            $dt = DateTimeImmutable::createFromFormat('!Ymd', $m[1].$m[2].$m[3], $defaultTz);
            if ($dt === false) {
                return null;
            }

            return [
                'formatted' => $dt->format('Y-m-d'),
                'all_day' => true,
                'ts' => $dt->getTimestamp(),
            ];
        }

        if (preg_match('/^(\d{4})(\d{2})(\d{2})T(\d{2})(\d{2})(\d{2})(Z)?$/', $clean, $m)) {
            $sourceTz = ($m[7] ?? '') === 'Z' ? new DateTimeZone('UTC') : $tz;
            $dt = DateTimeImmutable::createFromFormat('!YmdHis', $m[1].$m[2].$m[3].$m[4].$m[5].$m[6], $sourceTz);
            if ($dt === false) {
                return null;
            }
            $local = $dt->setTimezone($defaultTz);

            return [
                'formatted' => $local->format('Y-m-d H:i'),
                'all_day' => false,
                'ts' => $local->getTimestamp(),
            ];
        }

        return null;
    }

    private static function unescape(string $value): string
    {
        return str_replace(['\\n', '\\N', '\\,', '\\;', '\\\\'], ["\n", "\n", ',', ';', '\\'], trim($value));
    }
}
