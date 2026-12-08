<?php

declare(strict_types=1);

namespace App\Infrastructure\Tools;

use DateTimeImmutable;
use DateTimeZone;

/**
 * Dependency-free RFC 5545 iCalendar (.ics) VEVENT parser with basic RRULE expansion
 * (DAILY, WEEKLY with BYDAY, MONTHLY, YEARLY, UNTIL, COUNT) for read-only calendar feeds.
 */
final class IcsParser
{
    private const WEEKDAY_MAP = [
        'MO' => 1,
        'TU' => 2,
        'WE' => 3,
        'TH' => 4,
        'FR' => 5,
        'SA' => 6,
        'SU' => 7,
    ];

    /**
     * Parses VEVENT entries (including recurring RRULE instances) falling within [$windowStart, $windowEnd].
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
                    foreach (self::expandEvent($current, $windowStart, $windowEnd, $tz) as $event) {
                        $events[] = $event;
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
     * @return list<array{summary: string, start: string, end: string|null, all_day: bool, location: string|null, description: string|null, start_ts: int}>
     */
    private static function expandEvent(
        array $fields,
        DateTimeImmutable $windowStart,
        DateTimeImmutable $windowEnd,
        DateTimeZone $defaultTz,
    ): array {
        if (!isset($fields['DTSTART'])) {
            return [];
        }
        $startInfo = self::parseDate($fields['DTSTART']['value'], $fields['DTSTART']['params'], $defaultTz);
        if ($startInfo === null) {
            return [];
        }

        $durationSeconds = null;
        if (isset($fields['DTEND'])) {
            $endInfo = self::parseDate($fields['DTEND']['value'], $fields['DTEND']['params'], $defaultTz);
            if ($endInfo !== null) {
                $durationSeconds = max(0, $endInfo['dt']->getTimestamp() - $startInfo['dt']->getTimestamp());
            }
        }

        $summary = isset($fields['SUMMARY']) ? self::unescape($fields['SUMMARY']['value']) : '(bez tytułu)';
        $summary = $summary !== '' ? $summary : '(bez tytułu)';
        $location = isset($fields['LOCATION']) ? trim(self::unescape($fields['LOCATION']['value'])) : '';
        $description = isset($fields['DESCRIPTION']) ? trim(self::unescape($fields['DESCRIPTION']['value'])) : '';
        if (mb_strlen($description) > 400) {
            $description = mb_substr($description, 0, 400).'…';
        }

        $occurrences = isset($fields['RRULE'])
            ? self::expandRrule($startInfo['dt'], $fields['RRULE']['value'], $windowStart, $windowEnd, $defaultTz)
            : [$startInfo['dt']];

        $results = [];
        $winStartTs = $windowStart->getTimestamp();
        $winEndTs = $windowEnd->getTimestamp();

        foreach ($occurrences as $dt) {
            $ts = $dt->getTimestamp();
            if ($ts < $winStartTs || $ts > $winEndTs) {
                continue;
            }
            $endFormatted = null;
            if ($durationSeconds !== null) {
                $endDt = $dt->modify('+'.$durationSeconds.' seconds');
                $endFormatted = $startInfo['all_day'] ? $endDt->format('Y-m-d') : $endDt->format('Y-m-d H:i');
            }
            $results[] = [
                'summary' => $summary,
                'start' => $startInfo['all_day'] ? $dt->format('Y-m-d') : $dt->format('Y-m-d H:i'),
                'end' => $endFormatted,
                'all_day' => $startInfo['all_day'],
                'location' => $location !== '' ? $location : null,
                'description' => $description !== '' ? $description : null,
                'start_ts' => $ts,
            ];
        }

        return $results;
    }

    /**
     * @return list<DateTimeImmutable>
     */
    private static function expandRrule(
        DateTimeImmutable $start,
        string $rruleRaw,
        DateTimeImmutable $windowStart,
        DateTimeImmutable $windowEnd,
        DateTimeZone $defaultTz,
    ): array {
        $parts = [];
        foreach (explode(';', trim($rruleRaw)) as $segment) {
            if (!str_contains($segment, '=')) {
                continue;
            }
            [$k, $v] = explode('=', $segment, 2);
            $parts[strtoupper(trim($k))] = strtoupper(trim($v));
        }

        $freq = $parts['FREQ'] ?? '';
        $interval = max(1, (int) ($parts['INTERVAL'] ?? 1));
        $count = isset($parts['COUNT']) && ctype_digit($parts['COUNT']) ? (int) $parts['COUNT'] : null;
        $until = null;
        if (isset($parts['UNTIL'])) {
            $parsedUntil = self::parseDate($parts['UNTIL'], [], $defaultTz);
            if ($parsedUntil !== null) {
                $until = $parsedUntil['dt'];
            }
        }

        $hardEndTs = $windowEnd->getTimestamp();
        if ($until !== null && $until->getTimestamp() < $hardEndTs) {
            $hardEndTs = $until->getTimestamp();
        }
        if ($start->getTimestamp() > $hardEndTs) {
            return [];
        }

        $byDays = [];
        if ($freq === 'WEEKLY' && isset($parts['BYDAY'])) {
            foreach (explode(',', $parts['BYDAY']) as $code) {
                $clean = substr(trim($code), -2);
                if (isset(self::WEEKDAY_MAP[$clean])) {
                    $byDays[] = self::WEEKDAY_MAP[$clean];
                }
            }
            sort($byDays);
        }

        $occurrences = [];
        $generated = 0;
        $maxSteps = 4000;
        $current = $start;
        $winStartTs = $windowStart->getTimestamp();

        for ($step = 0; $step < $maxSteps; $step++) {
            if ($freq === 'WEEKLY' && $byDays !== []) {
                $weekMonday = $current->modify('monday this week')->setTime(
                    (int) $start->format('H'),
                    (int) $start->format('i'),
                    (int) $start->format('s'),
                );
                foreach ($byDays as $isoDay) {
                    $candidate = $weekMonday->modify('+'.($isoDay - 1).' days');
                    if ($candidate->getTimestamp() < $start->getTimestamp()) {
                        continue;
                    }
                    if ($candidate->getTimestamp() > $hardEndTs) {
                        return $occurrences;
                    }
                    $generated++;
                    if ($candidate->getTimestamp() >= $winStartTs) {
                        $occurrences[] = $candidate;
                    }
                    if ($count !== null && $generated >= $count) {
                        return $occurrences;
                    }
                }
                $current = $current->modify('+'.$interval.' weeks');
                if ($current->modify('monday this week')->getTimestamp() > $hardEndTs) {
                    break;
                }
                continue;
            }

            if ($current->getTimestamp() > $hardEndTs) {
                break;
            }
            $generated++;
            if ($current->getTimestamp() >= $winStartTs) {
                $occurrences[] = $current;
            }
            if ($count !== null && $generated >= $count) {
                break;
            }

            $next = match ($freq) {
                'DAILY' => $current->modify('+'.$interval.' days'),
                'WEEKLY' => $current->modify('+'.$interval.' weeks'),
                'MONTHLY' => $current->modify('+'.$interval.' months'),
                'YEARLY' => $current->modify('+'.$interval.' years'),
                default => null,
            };
            if ($next === null || $next->getTimestamp() <= $current->getTimestamp()) {
                break;
            }
            $current = $next;
        }

        return $occurrences;
    }

    /**
     * @param list<string> $params
     * @return array{dt: DateTimeImmutable, all_day: bool}|null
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

            return ['dt' => $dt, 'all_day' => true];
        }

        if (preg_match('/^(\d{4})(\d{2})(\d{2})T(\d{2})(\d{2})(\d{2})(Z)?$/', $clean, $m)) {
            $sourceTz = ($m[7] ?? '') === 'Z' ? new DateTimeZone('UTC') : $tz;
            $dt = DateTimeImmutable::createFromFormat('!YmdHis', $m[1].$m[2].$m[3].$m[4].$m[5].$m[6], $sourceTz);
            if ($dt === false) {
                return null;
            }

            return ['dt' => $dt->setTimezone($defaultTz), 'all_day' => false];
        }

        return null;
    }

    private static function unescape(string $value): string
    {
        return str_replace(['\\n', '\\N', '\\,', '\\;', '\\\\'], ["\n", "\n", ',', ';', '\\'], trim($value));
    }
}
