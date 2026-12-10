<?php

declare(strict_types=1);

namespace Tests;

use App\Infrastructure\Mail\ImapReadOnlyClient;
use App\Service\MailPriorityClassifier;
use PHPUnit\Framework\TestCase;

final class MailPriorityClassifierTest extends TestCase
{
    public function testClassifiesAndSortsEmailsDeterministicallyByPriority(): void
    {
        $classifier = new MailPriorityClassifier(knownContacts: ['anna.kowalska@example.pl']);

        $messages = [
            [
                'uid' => 10,
                'from' => 'Newsletter <newsletter@sklep.pl>',
                'subject' => 'Wielka promocja weekendowa',
                'date' => '2026-12-08',
                'labels' => [],
                'list_unsubscribe' => true,
            ],
            [
                'uid' => 11,
                'from' => 'Billing <billing@netflix.com>',
                'subject' => 'Twoja subskrypcja wygasa za 3 dni',
                'date' => '2026-12-08',
                'labels' => ['Subskrypcje'],
                'list_unsubscribe' => false,
            ],
            [
                'uid' => 12,
                'from' => 'Jan Nowak <jan.nowak@firma.pl>',
                'subject' => 'Spotkanie w czwartek',
                'date' => '2026-12-08',
                'labels' => [],
                'list_unsubscribe' => false,
            ],
            [
                'uid' => 13,
                'from' => 'ePUAP <powiadomienia@epuap.gov.pl>',
                'subject' => 'Nowa korespondencja z Urzędu Skarbowego',
                'date' => '2026-12-08',
                'labels' => [],
                'list_unsubscribe' => false,
            ],
            [
                'uid' => 14,
                'from' => 'ZUS PUE <noreply@zus.pl>',
                'subject' => 'Informacja o składkach ZUS',
                'date' => '2026-12-08',
                'labels' => [],
                'list_unsubscribe' => true,
            ],
            [
                'uid' => 15,
                'from' => 'Anna Kowalska <anna.kowalska@example.pl>',
                'subject' => 'Pytanie o dokumenty',
                'date' => '2026-12-08',
                'labels' => [],
                'list_unsubscribe' => true,
            ],
        ];

        $result = $classifier->triage($messages);

        self::assertSame([
            MailPriorityClassifier::P1_URGENT => 2,
            MailPriorityClassifier::P2_PEOPLE => 2,
            MailPriorityClassifier::P3_PAYMENTS => 1,
            MailPriorityClassifier::P4_OTHER => 1,
        ], $result['summary']);

        // Sorted P1 -> P2 -> P3 -> P4 (newest UID first inside the same priority)
        self::assertSame([14, 13, 15, 12, 11, 10], array_column($result['messages'], 'uid'));
        self::assertSame(MailPriorityClassifier::P1_URGENT, $result['messages'][0]['priority']);
        self::assertSame(MailPriorityClassifier::P1_URGENT, $result['messages'][1]['priority']);
        self::assertSame(MailPriorityClassifier::P2_PEOPLE, $result['messages'][2]['priority']);
        self::assertSame(MailPriorityClassifier::P2_PEOPLE, $result['messages'][3]['priority']);
        self::assertSame(MailPriorityClassifier::P3_PAYMENTS, $result['messages'][4]['priority']);
        self::assertSame(MailPriorityClassifier::P4_OTHER, $result['messages'][5]['priority']);
    }

    public function testMinPriorityFiltersOutAutomatedNoiseBeforeLlm(): void
    {
        $classifier = new MailPriorityClassifier();
        $result = $classifier->triage([
            [
                'uid' => 1,
                'from' => 'Promo <noreply@shop.com>',
                'subject' => 'Wyprzedaż',
                'date' => '2026-12-08',
                'list_unsubscribe' => true,
            ],
            [
                'uid' => 2,
                'from' => 'Stripe <noreply@stripe.com>',
                'subject' => 'Faktura #2026/12',
                'date' => '2026-12-08',
                'list_unsubscribe' => false,
            ],
        ], MailPriorityClassifier::P3_PAYMENTS);

        self::assertCount(1, $result['messages']);
        self::assertSame(2, $result['messages'][0]['uid']);
        self::assertSame(1, $result['summary'][MailPriorityClassifier::P4_OTHER]);
    }

    public function testParsesGmailXgmLabelsFromImapResponse(): void
    {
        $lines = [
            '* 12 FETCH (UID 405 X-GM-LABELS (\Inbox "Urząd" Płatności "\Important") BODY[HEADER.FIELDS (FROM SUBJECT DATE)] {12}'."\r\n",
            "From: a@b.pl\r\n",
            ")\r\n",
            "H1 OK Success\r\n",
        ];

        $labels = ImapReadOnlyClient::parseGmailLabels($lines);
        self::assertSame(['Urząd', 'Płatności'], $labels);
    }
}
