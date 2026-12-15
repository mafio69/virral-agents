<?php

declare(strict_types=1);

namespace Tests;

use App\Infrastructure\Database\ConnectionFactory;
use App\Infrastructure\Database\MigrationRunner;
use App\Infrastructure\DataProtection\DataProtectionMigration;
use App\Infrastructure\DataProtection\SodiumDataCipher;
use App\Repository\ChatRepository;
use PDO;
use PHPUnit\Framework\TestCase;

final class ReplyAttemptRecoveryTest extends TestCase
{
    private function createRepository(): array
    {
        $pdo = new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->exec('PRAGMA foreign_keys = ON;');
        (new MigrationRunner($pdo))->run();

        $pdo->exec("INSERT INTO users (email, password_hash, created_at) VALUES ('owner@example.com', 'hash', '2026-12-15 00:00:00')");
        $userId = (int) $pdo->lastInsertId();

        $cipher = new SodiumDataCipher(str_repeat('b', 64));
        (new DataProtectionMigration($pdo, $cipher))->run();
        $repo = new ChatRepository($pdo, $cipher);

        return [$pdo, $repo, $userId];
    }

    public function testStaleRunningReplyExpiresAutomaticallyOnReadAndAllowsRetry(): void
    {
        [$pdo, $repo, $userId] = $this->createRepository();
        $chatId = $repo->create($userId, 'Rozmowa testowa', 'google:gemini-flash-latest');
        $messageId = $repo->addMessage($chatId, 'user', 'Pytanie testowe');

        $staleStartedAt = time() - ChatRepository::STALE_REPLY_TIMEOUT_SECONDS - 10;
        $repo->startReply($messageId, true, $staleStartedAt);

        $messages = $repo->findMessagesByChatId($chatId);
        $this->assertCount(1, $messages);
        $this->assertSame('failed', $messages[0]['reply_status']);

        $research = $repo->claimRetry($messageId);
        $this->assertTrue($research);

        $statusAfterClaim = $pdo->query('SELECT status FROM chat_reply_attempts WHERE message_id = '.$messageId)->fetchColumn();
        $this->assertSame('running', $statusAfterClaim);
    }

    public function testFreshRunningReplyIsNotExpiredPrematurely(): void
    {
        [, $repo, $userId] = $this->createRepository();
        $chatId = $repo->create($userId, 'Rozmowa aktywna', 'google:gemini-flash-latest');
        $messageId = $repo->addMessage($chatId, 'user', 'Aktywne pytanie');

        $repo->startReply($messageId, false, time() - 30);

        $messages = $repo->findMessagesByChatId($chatId);
        $this->assertSame('running', $messages[0]['reply_status']);
    }

    public function testFileDatabaseEnablesWalJournalMode(): void
    {
        $tmpPath = sys_get_temp_dir().'/virral-wal-test-'.bin2hex(random_bytes(6)).'.sqlite';
        try {
            $pdo = (new ConnectionFactory($tmpPath))->create();
            $mode = strtolower((string) $pdo->query('PRAGMA journal_mode;')->fetchColumn());
            $this->assertSame('wal', $mode);
        } finally {
            foreach ([$tmpPath, $tmpPath.'-wal', $tmpPath.'-shm'] as $file) {
                if (is_file($file)) {
                    @unlink($file);
                }
            }
        }
    }
}
