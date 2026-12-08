<?php

declare(strict_types=1);

namespace App\Repository;

use App\Infrastructure\DataProtection\DataCipherInterface;
use App\Infrastructure\DataProtection\ProtectedStore;
use PDO;

/**
 * Encrypted SQLite store for resumable agent tool runs waiting for explicit Allow/Deny approval.
 */
final readonly class AgentApprovalRepository
{
    public const STATUS_WAITING = 'waiting_approval';
    public const STATUS_ALLOWED = 'allowed';
    public const STATUS_DENIED = 'denied';
    public const STATUS_EXPIRED = 'expired';
    public const STATUS_FAILED = 'failed';

    private ProtectedStore $store;

    public function __construct(private PDO $pdo, DataCipherInterface $cipher)
    {
        $this->store = new ProtectedStore($pdo, $cipher);
    }

    /**
     * @param array<string, mixed> $arguments
     * @param array<string, mixed> $state
     */
    public function createPending(
        int $userId,
        int $chatId,
        string $toolName,
        string $risk,
        array $arguments,
        array $state,
    ): int {
        return $this->store->insert('agent_pending_approvals', [
            'user_id' => $userId,
            'chat_id' => $chatId,
            'tool_name' => $toolName,
            'risk' => $risk,
            'status' => self::STATUS_WAITING,
            'arguments_json' => json_encode($arguments, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'state_json' => json_encode($state, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'created_at' => date('Y-m-d H:i:s'),
            'resolved_at' => null,
        ]);
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findByIdForUser(int $id, int $userId): ?array
    {
        $stmt = $this->pdo->prepare(
            'SELECT * FROM agent_pending_approvals WHERE id = :id AND user_id = :user_id'
        );
        $stmt->execute(['id' => $id, 'user_id' => $userId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            return null;
        }

        return $this->hydrate($row);
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findPendingForChat(int $chatId, int $userId): ?array
    {
        $stmt = $this->pdo->prepare(
            'SELECT * FROM agent_pending_approvals
             WHERE chat_id = :chat_id AND user_id = :user_id AND status = :status
             ORDER BY id DESC LIMIT 1'
        );
        $stmt->execute([
            'chat_id' => $chatId,
            'user_id' => $userId,
            'status' => self::STATUS_WAITING,
        ]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            return null;
        }

        return $this->hydrate($row);
    }

    public function markResolved(int $id, string $status): void
    {
        $stmt = $this->pdo->prepare(
            'UPDATE agent_pending_approvals SET status = :status, resolved_at = :resolved_at WHERE id = :id'
        );
        $stmt->execute([
            'status' => $status,
            'resolved_at' => date('Y-m-d H:i:s'),
            'id' => $id,
        ]);
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function hydrate(array $row): array
    {
        $decrypted = $this->store->decrypt('agent_pending_approvals', $row);
        $arguments = json_decode((string) $decrypted['arguments_json'], true);
        $state = json_decode((string) $decrypted['state_json'], true);

        return [
            'id' => (int) $decrypted['id'],
            'user_id' => (int) $decrypted['user_id'],
            'chat_id' => (int) $decrypted['chat_id'],
            'tool_name' => (string) $decrypted['tool_name'],
            'risk' => (string) $decrypted['risk'],
            'status' => (string) $decrypted['status'],
            'arguments' => is_array($arguments) ? $arguments : [],
            'state' => is_array($state) ? $state : [],
            'created_at' => (string) $decrypted['created_at'],
            'resolved_at' => $decrypted['resolved_at'] !== null ? (string) $decrypted['resolved_at'] : null,
        ];
    }
}
