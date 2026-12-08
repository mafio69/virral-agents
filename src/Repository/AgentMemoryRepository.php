<?php

declare(strict_types=1);

namespace App\Repository;

use App\Exception\ValidationException;
use App\Infrastructure\DataProtection\DataCipherInterface;
use App\Infrastructure\DataProtection\ProtectedStore;
use App\Service\AgentSecretRedactor;
use PDO;

/**
 * Encrypted long-term agent memory scoped per user (only used in /agents, never in /chat).
 */
final readonly class AgentMemoryRepository
{
    /** @var list<string> */
    public const CATEGORIES = ['preference', 'fact', 'rule', 'project'];
    public const MAX_TITLE_LENGTH = 120;
    public const MAX_CONTENT_LENGTH = 1000;
    public const MAX_ITEMS_PER_USER = 100;

    private ProtectedStore $store;

    public function __construct(private PDO $pdo, DataCipherInterface $cipher)
    {
        $this->store = new ProtectedStore($pdo, $cipher);
    }

    /**
     * @return array{id: int, category: string, title: string, content: string, created_at: string, updated_at: string}
     */
    public function create(int $userId, string $category, string $title, string $content): array
    {
        $normCategory = self::normalizeCategory($category);
        $cleanTitle = self::sanitizeField($title, self::MAX_TITLE_LENGTH, 'Tytuł wpisu pamięci nie może być pusty.');
        $cleanContent = self::sanitizeField($content, self::MAX_CONTENT_LENGTH, 'Treść wpisu pamięci nie może być pusta.');

        $countStmt = $this->pdo->prepare('SELECT COUNT(*) FROM agent_memory WHERE user_id = :user_id');
        $countStmt->execute(['user_id' => $userId]);
        if ((int) $countStmt->fetchColumn() >= self::MAX_ITEMS_PER_USER) {
            throw new ValidationException(sprintf('Osiągnięto maksymalną liczbę wpisów pamięci (%d). Usuń nieaktualne wpisy.', self::MAX_ITEMS_PER_USER));
        }

        $now = date('Y-m-d H:i:s');
        $id = $this->store->insert('agent_memory', [
            'user_id' => $userId,
            'category' => $normCategory,
            'title' => $cleanTitle,
            'content' => $cleanContent,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        return [
            'id' => $id,
            'category' => $normCategory,
            'title' => $cleanTitle,
            'content' => $cleanContent,
            'created_at' => $now,
            'updated_at' => $now,
        ];
    }

    /**
     * @return list<array{id: int, category: string, title: string, content: string, created_at: string, updated_at: string}>
     */
    public function listForUser(int $userId, int $limit = 50): array
    {
        $safeLimit = max(1, min(self::MAX_ITEMS_PER_USER, $limit));
        $stmt = $this->pdo->prepare(
            'SELECT * FROM agent_memory WHERE user_id = :user_id ORDER BY updated_at DESC, id DESC LIMIT :limit'
        );
        $stmt->bindValue('user_id', $userId, PDO::PARAM_INT);
        $stmt->bindValue('limit', $safeLimit, PDO::PARAM_INT);
        $stmt->execute();

        $items = [];
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $items[] = $this->hydrate($row);
        }

        return $items;
    }

    /**
     * @return array{id: int, category: string, title: string, content: string, created_at: string, updated_at: string}|null
     */
    public function findByIdForUser(int $id, int $userId): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM agent_memory WHERE id = :id AND user_id = :user_id');
        $stmt->execute(['id' => $id, 'user_id' => $userId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            return null;
        }

        return $this->hydrate($row);
    }

    /**
     * @return array{id: int, category: string, title: string, content: string, created_at: string, updated_at: string}|null
     */
    public function updateForUser(int $id, int $userId, string $category, string $title, string $content): ?array
    {
        $existing = $this->findByIdForUser($id, $userId);
        if ($existing === null) {
            return null;
        }

        $normCategory = self::normalizeCategory($category);
        $cleanTitle = self::sanitizeField($title, self::MAX_TITLE_LENGTH, 'Tytuł wpisu pamięci nie może być pusty.');
        $cleanContent = self::sanitizeField($content, self::MAX_CONTENT_LENGTH, 'Treść wpisu pamięci nie może być pusta.');
        $now = date('Y-m-d H:i:s');

        $this->store->update('agent_memory', $id, [
            'user_id' => $userId,
            'category' => $normCategory,
            'title' => $cleanTitle,
            'content' => $cleanContent,
            'updated_at' => $now,
        ]);

        return [
            'id' => $id,
            'category' => $normCategory,
            'title' => $cleanTitle,
            'content' => $cleanContent,
            'created_at' => $existing['created_at'],
            'updated_at' => $now,
        ];
    }

    public function deleteForUser(int $id, int $userId): bool
    {
        $stmt = $this->pdo->prepare('DELETE FROM agent_memory WHERE id = :id AND user_id = :user_id');
        $stmt->execute(['id' => $id, 'user_id' => $userId]);

        return $stmt->rowCount() > 0;
    }

    /**
     * Formats active user memories as a bounded system prompt block for /agents.
     */
    public function formatPromptBlockForUser(int $userId, int $maxEntries = 30, int $maxChars = 3000): string
    {
        if ($userId <= 0) {
            return '';
        }
        $entries = $this->listForUser($userId, $maxEntries);
        if ($entries === []) {
            return '';
        }

        $labels = [
            'preference' => 'Preferencja',
            'fact' => 'Fakt',
            'rule' => 'Zasada',
            'project' => 'Projekt',
        ];

        $lines = [
            'PAMIĘĆ UŻYTKOWNIKA (zatwierdzone przez użytkownika fakty, preferencje i zasady — uwzględniaj je w odpowiedziach):',
        ];
        $usedChars = mb_strlen($lines[0]);

        foreach ($entries as $entry) {
            $tag = $labels[$entry['category']] ?? 'Fakt';
            $line = sprintf('- [%s] %s: %s', $tag, $entry['title'], $entry['content']);
            $lineLen = mb_strlen($line) + 1;
            if ($usedChars + $lineLen > $maxChars) {
                break;
            }
            $lines[] = $line;
            $usedChars += $lineLen;
        }

        if (count($lines) === 1) {
            return '';
        }

        return implode("\n", $lines);
    }

    /**
     * @param array<string, mixed> $row
     * @return array{id: int, category: string, title: string, content: string, created_at: string, updated_at: string}
     */
    private function hydrate(array $row): array
    {
        $decrypted = $this->store->decrypt('agent_memory', $row);

        return [
            'id' => (int) $decrypted['id'],
            'category' => (string) $decrypted['category'],
            'title' => (string) $decrypted['title'],
            'content' => (string) $decrypted['content'],
            'created_at' => (string) $decrypted['created_at'],
            'updated_at' => (string) $decrypted['updated_at'],
        ];
    }

    private static function normalizeCategory(string $category): string
    {
        $normalized = strtolower(trim($category));
        if (!in_array($normalized, self::CATEGORIES, true)) {
            throw new ValidationException('Nieprawidłowa kategoria pamięci. Dozwolone: preference, fact, rule, project.');
        }

        return $normalized;
    }

    private static function sanitizeField(string $value, int $maxLength, string $emptyError): string
    {
        $trimmed = trim(AgentSecretRedactor::redactString($value));
        if ($trimmed === '') {
            throw new ValidationException($emptyError);
        }
        if (mb_strlen($trimmed) > $maxLength) {
            $trimmed = mb_substr($trimmed, 0, $maxLength);
        }

        return $trimmed;
    }
}
