<?php

declare(strict_types=1);

namespace App\Infrastructure\Database;

use PDO;

final class MigrationRunner
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    public function run(): void
    {
        $sql = <<<SQL
CREATE TABLE IF NOT EXISTS data_protection_state (
    id INTEGER PRIMARY KEY CHECK (id = 1),
    version INTEGER NOT NULL,
    key_check TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS users (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    email TEXT NOT NULL UNIQUE,
    password_hash TEXT NOT NULL,
    created_at TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS login_attempts (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    email_key TEXT NOT NULL,
    ip_key TEXT NOT NULL,
    attempted_at INTEGER NOT NULL
);
CREATE INDEX IF NOT EXISTS login_attempts_email ON login_attempts (email_key, attempted_at);
CREATE INDEX IF NOT EXISTS login_attempts_ip ON login_attempts (ip_key, attempted_at);
CREATE INDEX IF NOT EXISTS login_attempts_expiry ON login_attempts (attempted_at);

CREATE TABLE IF NOT EXISTS sessions (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    user_id INTEGER NOT NULL,
    token TEXT NOT NULL UNIQUE,
    created_at TEXT NOT NULL,
    expires_at TEXT NOT NULL,
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
);

CREATE TABLE IF NOT EXISTS chats (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    user_id INTEGER NOT NULL,
    title TEXT NOT NULL,
    created_at TEXT NOT NULL,
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
);

CREATE TABLE IF NOT EXISTS chat_messages (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    chat_id INTEGER NOT NULL,
    role TEXT NOT NULL,
    content TEXT NOT NULL,
    kind TEXT NOT NULL DEFAULT 'message',
    created_at TEXT NOT NULL,
    FOREIGN KEY (chat_id) REFERENCES chats(id) ON DELETE CASCADE
);

CREATE TABLE IF NOT EXISTS chat_reply_attempts (
    message_id INTEGER PRIMARY KEY,
    research INTEGER NOT NULL DEFAULT 0,
    status TEXT NOT NULL CHECK (status IN ('running', 'failed', 'done')),
    started_at INTEGER DEFAULT NULL,
    FOREIGN KEY (message_id) REFERENCES chat_messages(id) ON DELETE CASCADE
);

CREATE TABLE IF NOT EXISTS chat_message_images (
    message_id INTEGER PRIMARY KEY,
    data_url TEXT NOT NULL,
    FOREIGN KEY (message_id) REFERENCES chat_messages(id) ON DELETE CASCADE
);

CREATE TABLE IF NOT EXISTS chat_usage (
    message_id INTEGER PRIMARY KEY,
    model TEXT NOT NULL,
    prompt_tokens INTEGER NOT NULL,
    completion_tokens INTEGER NOT NULL,
    created_at TEXT NOT NULL,
    FOREIGN KEY (message_id) REFERENCES chat_messages(id) ON DELETE CASCADE
);

CREATE TABLE IF NOT EXISTS research_workspaces (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    user_id INTEGER NOT NULL,
    chat_id INTEGER NOT NULL DEFAULT 0,
    payload TEXT NOT NULL,
    version INTEGER NOT NULL DEFAULT 0,
    UNIQUE (user_id, chat_id)
);

CREATE TABLE IF NOT EXISTS tasks (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    user_id INTEGER NOT NULL,
    title TEXT NOT NULL,
    description TEXT DEFAULT NULL,
    status TEXT NOT NULL,
    created_at TEXT NOT NULL,
    updated_at TEXT NOT NULL,
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
);

CREATE TABLE IF NOT EXISTS ai_urls (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    url TEXT NOT NULL UNIQUE,
    description TEXT DEFAULT NULL,
    created_at TEXT NOT NULL,
    updated_at TEXT NOT NULL,
    deleted_at TEXT DEFAULT NULL
);
CREATE TABLE IF NOT EXISTS ai_providers (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    name TEXT NOT NULL,
    providers_secret TEXT NOT NULL,
    description TEXT DEFAULT NULL,
    url_id INTEGER DEFAULT NULL,
    docs_url_id INTEGER DEFAULT NULL,
    created_at TEXT NOT NULL,
    updated_at TEXT NOT NULL,
    deleted_at TEXT DEFAULT NULL
);
CREATE TABLE IF NOT EXISTS ai_models (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    provider_id INTEGER NOT NULL,
    id_model TEXT NOT NULL,
    name_display TEXT NOT NULL,
    endpoint_url_id INTEGER NOT NULL,
    url_id INTEGER DEFAULT NULL,
    description TEXT DEFAULT NULL,
    category TEXT NOT NULL DEFAULT 'llm',
    price_in REAL DEFAULT NULL,
    price_out REAL DEFAULT NULL,
    price_cache REAL DEFAULT NULL,
    created_at TEXT NOT NULL,
    updated_at TEXT NOT NULL,
    deleted_at TEXT DEFAULT NULL
);
CREATE TABLE IF NOT EXISTS agent_pending_approvals (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    user_id INTEGER NOT NULL,
    chat_id INTEGER NOT NULL DEFAULT 0,
    tool_name TEXT NOT NULL,
    risk TEXT NOT NULL,
    status TEXT NOT NULL CHECK (status IN ('waiting_approval', 'allowed', 'denied', 'expired', 'failed')),
    arguments_json TEXT NOT NULL,
    state_json TEXT NOT NULL,
    created_at TEXT NOT NULL,
    resolved_at TEXT DEFAULT NULL
);
CREATE INDEX IF NOT EXISTS agent_pending_approvals_user_status ON agent_pending_approvals (user_id, status, created_at);
CREATE TABLE IF NOT EXISTS agent_audit_log (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    user_id INTEGER NOT NULL,
    chat_id INTEGER NOT NULL DEFAULT 0,
    tool_name TEXT NOT NULL,
    risk TEXT NOT NULL,
    decision TEXT NOT NULL CHECK (decision IN ('auto', 'allow', 'deny', 'blocked')),
    status TEXT NOT NULL,
    arguments_json TEXT NOT NULL,
    result_json TEXT NOT NULL,
    mode TEXT NOT NULL DEFAULT 'chat',
    created_at TEXT NOT NULL
);
CREATE INDEX IF NOT EXISTS agent_audit_log_user_created ON agent_audit_log (user_id, created_at DESC);
CREATE INDEX IF NOT EXISTS agent_audit_log_write_day ON agent_audit_log (risk, decision, status, created_at);
CREATE TABLE IF NOT EXISTS agent_memory (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    user_id INTEGER NOT NULL,
    category TEXT NOT NULL CHECK (category IN ('preference', 'fact', 'rule', 'project')),
    title TEXT NOT NULL,
    content TEXT NOT NULL,
    created_at TEXT NOT NULL,
    updated_at TEXT NOT NULL,
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
);
CREATE INDEX IF NOT EXISTS agent_memory_user_updated ON agent_memory (user_id, updated_at DESC, id DESC);
CREATE TABLE IF NOT EXISTS agent_budget_grants (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    user_id INTEGER NOT NULL,
    day TEXT NOT NULL,
    extra_tokens INTEGER NOT NULL,
    created_at TEXT NOT NULL,
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
);
CREATE INDEX IF NOT EXISTS agent_budget_grants_user_day ON agent_budget_grants (user_id, day);
SQL;

        $this->pdo->exec($sql);

        $this->addColumnIfNotExists('users', 'email_ciphertext', 'TEXT DEFAULT NULL');
        $this->addColumnIfNotExists('users', 'email_verification_token', 'TEXT DEFAULT NULL');
        $this->addColumnIfNotExists('users', 'email_confirmed_at', 'TEXT DEFAULT NULL');
        $this->addColumnIfNotExists('users', 'password_reset_token', 'TEXT DEFAULT NULL');
        $this->addColumnIfNotExists('users', 'password_reset_expires_at', 'TEXT DEFAULT NULL');
        if ($this->addColumnIfNotExists('users', 'role', "TEXT NOT NULL DEFAULT 'user'")) {
            // One-time: the pre-existing owner (earliest account) becomes admin; later accounts keep 'user'.
            $this->pdo->exec("UPDATE users SET role = 'admin' WHERE id = (SELECT MIN(id) FROM users)");
        }
        $this->addColumnIfNotExists('chats', 'model', "TEXT DEFAULT '".\App\Infrastructure\AI\OvhModelDefaults::MODEL."'");
        $this->addColumnIfNotExists('chats', 'mode', "TEXT NOT NULL DEFAULT 'chat'");
        $this->addColumnIfNotExists('chat_messages', 'kind', "TEXT NOT NULL DEFAULT 'message'");
        $this->addColumnIfNotExists('chat_reply_attempts', 'started_at', 'INTEGER DEFAULT NULL');
    }

    private function addColumnIfNotExists(string $table, string $column, string $definition): bool
    {
        $stmt = $this->pdo->query("PRAGMA table_info($table)");
        $columns = $stmt->fetchAll(PDO::FETCH_COLUMN, 1);

        if (!in_array($column, $columns, true)) {
            $this->pdo->exec("ALTER TABLE $table ADD COLUMN $column $definition");
            return true;
        }

        return false;
    }
}
