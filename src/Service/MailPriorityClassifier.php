<?php

declare(strict_types=1);

namespace App\Service;

/**
 * Deterministic PHP email priority classifier & sorter so the LLM wastes zero tokens
 * filtering newsletters or sorting messages:
 * - P1_URGENT   (rank 1): gov.pl, ZUS, Urząd Skarbowy, ePUAP, urgent labels
 * - P2_PEOPLE   (rank 2): known contacts / real humans (non-bulk, non-noreply)
 * - P3_PAYMENTS (rank 3): invoices, payments, expiring subscriptions, payment labels
 * - P4_OTHER    (rank 4): newsletters, automated notifications, promotions
 */
final readonly class MailPriorityClassifier
{
    public const P1_URGENT = 'P1_URGENT';
    public const P2_PEOPLE = 'P2_PEOPLE';
    public const P3_PAYMENTS = 'P3_PAYMENTS';
    public const P4_OTHER = 'P4_OTHER';

    public const PRIORITY_RANK = [
        self::P1_URGENT => 1,
        self::P2_PEOPLE => 2,
        self::P3_PAYMENTS => 3,
        self::P4_OTHER => 4,
    ];

    public const PRIORITY_LABELS = [
        self::P1_URGENT => 'Urząd / pilne (gov.pl, ZUS, US)',
        self::P2_PEOPLE => 'Kontakt / email od człowieka',
        self::P3_PAYMENTS => 'Płatności / kończące się subskrypcje',
        self::P4_OTHER => 'Pozostałe / automaty',
    ];

    private const URGENT_KEYWORDS = [
        'urząd skarbowy',
        'urzad skarbowy',
        'zakład ubezpieczeń społecznych',
        'zaklad ubezpieczen spolecznych',
        'zus',
        'epuap',
        'e-doręczenia',
        'e-doreczenia',
        'krajowa administracja skarbowa',
        'decyzja administracyjna',
        'wezwanie do zapłaty',
        'wezwanie do zaplaty',
        'mandat',
        'sąd rejonowy',
        'sad rejonowy',
    ];

    private const PAYMENT_KEYWORDS = [
        'faktura',
        'invoice',
        'płatność',
        'platnosc',
        'payment',
        'subskrypcja',
        'subscription',
        'odnowienie',
        'renewal',
        'wygasa',
        'expiring',
        'kończy się',
        'konczy sie',
        'rachunek',
        'przelew',
        'billing',
        'receipt',
        'paragon',
        'opłata',
        'oplata',
        'nieudana płatność',
        'payment failed',
    ];

    private const AUTOMATED_LOCAL_PARTS = [
        'noreply',
        'no-reply',
        'donotreply',
        'do-not-reply',
        'notifications',
        'notification',
        'newsletter',
        'news',
        'mailer-daemon',
        'postmaster',
        'bounce',
        'marketing',
        'promo',
        'offers',
        'automated',
        'robot',
        'alerts',
        'alert',
        'billing',
        'invoices',
        'payments',
        'receipts',
        'support',
        'info',
    ];

    /**
     * @param list<string> $urgentDomains
     * @param list<string> $urgentLabels
     * @param list<string> $peopleLabels
     * @param list<string> $paymentLabels
     * @param list<string> $knownContacts
     */
    public function __construct(
        private array $urgentDomains = ['gov.pl', 'zus.pl', 'epuap.gov.pl', 'podatki.gov.pl', 'mf.gov.pl', 'ms.gov.pl', 'biznes.gov.pl', 'ceidg.gov.pl'],
        private array $urgentLabels = ['Urząd', 'Urzędy', 'ZUS', 'US', 'Pilne', 'Gov'],
        private array $peopleLabels = ['Ludzie', 'Kontakty', 'Rodzina', 'Klienci', 'Ważne'],
        private array $paymentLabels = ['Płatności', 'Platnosci', 'Faktury', 'Subskrypcje', 'Rachunki', 'Bank'],
        private array $knownContacts = [],
    ) {
    }

    /**
     * @param array<string, mixed> $message
     * @return array{priority: string, priority_rank: int, priority_label: string, reason: string}
     */
    public function classify(array $message): array
    {
        $from = (string) ($message['from'] ?? '');
        $subject = (string) ($message['subject'] ?? '');
        $labels = is_array($message['labels'] ?? null) ? array_map('strval', $message['labels']) : [];
        $email = self::extractEmailAddress($from);
        $domain = self::extractDomain($email);
        $haystack = mb_strtolower($from.' '.$subject);

        // 1. P1_URGENT: gov.pl, ZUS, Urząd Skarbowy, urgent labels
        if ($this->matchesDomain($domain, $this->urgentDomains)) {
            return $this->result(self::P1_URGENT, 'domena urzędowa ('.$domain.')');
        }
        if ($this->hasMatchingLabel($labels, $this->urgentLabels)) {
            return $this->result(self::P1_URGENT, 'etykieta urzędowa/pilna');
        }
        foreach (self::URGENT_KEYWORDS as $keyword) {
            if (self::containsWordOrPhrase($haystack, $keyword)) {
                return $this->result(self::P1_URGENT, 'słowo kluczowe urzędowe ('.$keyword.')');
            }
        }

        // 2. P2_PEOPLE: known contacts or explicit people labels
        if ($email !== '' && $this->isKnownContact($email)) {
            return $this->result(self::P2_PEOPLE, 'kontakt z książki adresowej');
        }
        if ($this->hasMatchingLabel($labels, $this->peopleLabels)) {
            return $this->result(self::P2_PEOPLE, 'etykieta kontaktów/ludzi');
        }

        // 3. P3_PAYMENTS: payment/subscription labels or keywords (checked before generic human heuristic
        //    so billing/invoices from automated senders land in P3, while personal emails stay P2)
        $isAutomated = $this->isAutomatedMessage($message, $email);
        if (!$isAutomated && $email !== '') {
            return $this->result(self::P2_PEOPLE, 'email bezpośrednio od człowieka');
        }

        if ($this->hasMatchingLabel($labels, $this->paymentLabels)) {
            return $this->result(self::P3_PAYMENTS, 'etykieta płatności/subskrypcji');
        }
        foreach (self::PAYMENT_KEYWORDS as $keyword) {
            if (str_contains($haystack, $keyword)) {
                return $this->result(self::P3_PAYMENTS, 'płatność/subskrypcja ('.$keyword.')');
            }
        }

        return $this->result(self::P4_OTHER, 'powiadomienie automatyczne / newsletter');
    }

    /**
     * Enriches, filters by optional minimum priority, and sorts messages deterministically (P1 -> P4, newest UID first).
     *
     * @param list<array<string, mixed>> $messages
     * @return array{messages: list<array<string, mixed>>, summary: array<string, int>}
     */
    public function triage(array $messages, ?string $minPriority = null): array
    {
        $summary = [
            self::P1_URGENT => 0,
            self::P2_PEOPLE => 0,
            self::P3_PAYMENTS => 0,
            self::P4_OTHER => 0,
        ];

        $maxRank = isset(self::PRIORITY_RANK[$minPriority ?? '']) ? self::PRIORITY_RANK[$minPriority] : 4;
        $enriched = [];

        foreach ($messages as $message) {
            $classification = $this->classify($message);
            $summary[$classification['priority']]++;

            if ($classification['priority_rank'] > $maxRank) {
                continue;
            }

            $enriched[] = [
                'uid' => (int) ($message['uid'] ?? 0),
                'priority' => $classification['priority'],
                'priority_label' => $classification['priority_label'],
                'reason' => $classification['reason'],
                'from' => (string) ($message['from'] ?? ''),
                'subject' => (string) ($message['subject'] ?? ''),
                'date' => (string) ($message['date'] ?? ''),
                'labels' => is_array($message['labels'] ?? null) ? array_values($message['labels']) : [],
                '_rank' => $classification['priority_rank'],
            ];
        }

        usort($enriched, static function (array $a, array $b): int {
            if ($a['_rank'] !== $b['_rank']) {
                return $a['_rank'] <=> $b['_rank'];
            }

            return $b['uid'] <=> $a['uid'];
        });

        $clean = array_map(static function (array $item): array {
            unset($item['_rank']);
            return $item;
        }, $enriched);

        return [
            'messages' => $clean,
            'summary' => $summary,
        ];
    }

    /**
     * @param array<string, mixed> $message
     */
    private function isAutomatedMessage(array $message, string $email): bool
    {
        if (!empty($message['list_unsubscribe'])) {
            return true;
        }
        $autoSubmitted = strtolower(trim((string) ($message['auto_submitted'] ?? '')));
        if ($autoSubmitted !== '' && $autoSubmitted !== 'no') {
            return true;
        }
        $precedence = strtolower(trim((string) ($message['precedence'] ?? '')));
        if (in_array($precedence, ['bulk', 'list', 'junk', 'auto_reply'], true)) {
            return true;
        }

        $localPart = str_contains($email, '@') ? strtolower(explode('@', $email, 2)[0]) : '';
        foreach (self::AUTOMATED_LOCAL_PARTS as $prefix) {
            if ($localPart === $prefix || str_starts_with($localPart, $prefix.'+') || str_starts_with($localPart, $prefix.'-') || str_starts_with($localPart, $prefix.'.')) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param list<string> $domains
     */
    private function matchesDomain(string $domain, array $domains): bool
    {
        if ($domain === '') {
            return false;
        }
        foreach ($domains as $candidate) {
            $norm = strtolower(trim($candidate));
            if ($norm === '') {
                continue;
            }
            if ($domain === $norm || str_ends_with($domain, '.'.$norm)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param list<string> $labels
     * @param list<string> $targets
     */
    private function hasMatchingLabel(array $labels, array $targets): bool
    {
        $normalizedTargets = array_map(static fn (string $t): string => mb_strtolower(trim($t)), $targets);
        foreach ($labels as $label) {
            $norm = mb_strtolower(trim($label, " \t\"'\\"));
            if ($norm !== '' && in_array($norm, $normalizedTargets, true)) {
                return true;
            }
        }

        return false;
    }

    private function isKnownContact(string $email): bool
    {
        $norm = strtolower(trim($email));
        foreach ($this->knownContacts as $contact) {
            if (strtolower(trim($contact)) === $norm) {
                return true;
            }
        }

        return false;
    }

    private static function extractEmailAddress(string $from): string
    {
        if (preg_match('/<([^<>\s]+@[^<>\s]+)>/', $from, $m)) {
            return strtolower(trim($m[1]));
        }
        if (preg_match('/([A-Za-z0-9._%+\-]+@[A-Za-z0-9.\-]+\.[A-Za-z]{2,})/', $from, $m)) {
            return strtolower(trim($m[1]));
        }

        return '';
    }

    private static function extractDomain(string $email): string
    {
        if (!str_contains($email, '@')) {
            return '';
        }

        return strtolower(trim(explode('@', $email, 2)[1]));
    }

    private static function containsWordOrPhrase(string $haystack, string $needle): bool
    {
        if (strlen($needle) <= 3) {
            return (bool) preg_match('/\b'.preg_quote($needle, '/').'\b/u', $haystack);
        }

        return str_contains($haystack, $needle);
    }

    /**
     * @return array{priority: string, priority_rank: int, priority_label: string, reason: string}
     */
    private function result(string $priority, string $reason): array
    {
        return [
            'priority' => $priority,
            'priority_rank' => self::PRIORITY_RANK[$priority],
            'priority_label' => self::PRIORITY_LABELS[$priority],
            'reason' => $reason,
        ];
    }
}
