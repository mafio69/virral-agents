<?php

declare(strict_types=1);

namespace App\Infrastructure\Mail;

/**
 * Strictly read-only mail reader contract (zero send/delete/modify operations).
 */
interface MailReaderInterface
{
    public function isConfigured(): bool;

    /**
     * Lists recent email headers from INBOX without modifying \Seen flags.
     *
     * @return list<array{uid: int, from: string, subject: string, date: string}>
     */
    public function listRecent(int $limit = 10, bool $unreadOnly = false): array;

    /**
     * Reads a single email by UID in strictly read-only mode (BODY.PEEK).
     *
     * @return array{uid: int, from: string, subject: string, date: string, body: string}|null
     */
    public function readByUid(int $uid): ?array;
}
