<?php

declare(strict_types=1);

namespace App\Repository;

use App\Infrastructure\DataProtection\DataCipherInterface;
use App\Infrastructure\DataProtection\ProtectedStore;
use App\Service\AgentSecretRedactor;
use PDO;

/**
 * Encrypted audit log of agent tool executions, approvals, denials, and policy blocks.
 */
final readonly class AgentAuditRepository
{
    private ProtectedStore $store;

    public function __construct(private PDO $pdo, DataCipherInterface $cipher)
    {
        $this->store = new ProtectedStore($pdo, $cipher);
    }

    /**
     * @param array<string, mixed> $arguments
     * @param array<string, mixed> $result
     */
    public function record(
        int $userId,
        int $chatId,
        string $toolName,
        string $risk,
        string $decision,
        string $status,
        array $arguments,
        array $result,
        string $mode = 'chat',
        ?string $createdAt = null,
    ): int {
        $safeArguments = AgentSecretRedactor::redact($arguments);
        $safeResult = AgentSecretRedactor::redact($result);

        return $this->store->insert('agent_audit_log', [
            'user_id' => $userId,
            'chat_id' => $chatId,
            'tool_name' => $toolName,
            'risk' => $risk,
            'decision' => $decision,
            'status' => $status,
            'arguments_json' => json_encode($safeArguments, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'result_json' => json_encode($safeResult, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'mode' => $mode,
            'created_at' => $createdAt ?? date('Y-m-d H:i:s'),
        ]);
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function findRecentForUser(int $userId, int $limit = 50): array
    {
        $safeLimit = max(1, min(100, $limit));
        $stmt = $this->pdo->prepare(
            'SELECT * FROM agent_audit_log WHERE user_id = :user_id ORDER BY id DESC LIMIT :limit'
        );
        $stmt->bindValue('user_id', $userId, PDO::PARAM_INT);
        $stmt->bindValue('limit', $safeLimit, PDO::PARAM_INT);
        $stmt->execute();

        $entries = [];
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $decrypted = $this->store->decrypt('agent_audit_log', $row);
            $arguments = json_decode((string) $decrypted['arguments_json'], true);
            $result = json_decode((string) $decrypted['result_json'], true);

            $entries[] = [
                'id' => (int) $decrypted['id'],
                'chat_id' => (int) $decrypted['chat_id'],
                'tool_name' => (string) $decrypted['tool_name'],
                'risk' => (string) $decrypted['risk'],
                'decision' => (string) $decrypted['decision'],
                'status' => (string) $decrypted['status'],
                'arguments' => is_array($arguments) ? $arguments : [],
                'result' => is_array($result) ? $result : [],
                'mode' => (string) $decrypted['mode'],
                'created_at' => (string) $decrypted['created_at'],
            ];
        }

        return $entries;
    }

    /**
     * Counts approved write/destructive executions on the given calendar day (YYYY-MM-DD).
     */
    public function countExecutedWritesToday(?string $date = null): int
    {
        $dayPrefix = ($date ?? date('Y-m-d')).'%';
        $stmt = $this->pdo->prepare(
            "SELECT COUNT(*) FROM agent_audit_log
             WHERE risk IN ('write', 'destructive')
               AND decision = 'allow'
               AND status != 'blocked'
               AND created_at LIKE :day_prefix"
        );
        $stmt->execute(['day_prefix' => $dayPrefix]);

        return (int) $stmt->fetchColumn();
    }
}
