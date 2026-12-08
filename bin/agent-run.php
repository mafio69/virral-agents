#!/usr/bin/env php
<?php

declare(strict_types=1);

use App\Dto\Chat\ModelSelector;
use App\Infrastructure\AI\AgentToolClientInterface;
use App\Infrastructure\AI\ChatModelRegistryInterface;
use App\Infrastructure\AI\OvhAiClient;
use App\Service\AgentCliRunner;
use DI\ContainerBuilder;

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "Ten skrypt może być uruchamiany wyłącznie z CLI.\n");
    exit(1);
}

require dirname(__DIR__).'/vendor/autoload.php';

$containerBuilder = new ContainerBuilder();
(require dirname(__DIR__).'/src/settings.php')($containerBuilder);
(require dirname(__DIR__).'/src/dependencies.php')($containerBuilder);
$container = $containerBuilder->build();

$settings = $container->get('settings');
$tasks = is_array($settings['agent']['tasks'] ?? null) ? $settings['agent']['tasks'] : [];

$args = array_slice($argv, 1);
$taskName = null;
$prompt = null;
$modelSelector = null;
$userId = null;

foreach ($args as $arg) {
    if ($arg === '--list') {
        if ($tasks === []) {
            echo "Brak zdefiniowanych zadań w config/app.php (agent.tasks).\n";
            exit(0);
        }
        echo "Dostępne zadania CLI (config/app.php -> agent.tasks):\n";
        foreach ($tasks as $name => $definition) {
            $desc = is_string($definition['prompt'] ?? null) ? $definition['prompt'] : '';
            echo sprintf("  - %s: %s\n", (string) $name, $desc);
        }
        exit(0);
    }
    if (str_starts_with($arg, '--prompt=')) {
        $prompt = trim(substr($arg, strlen('--prompt=')));
        continue;
    }
    if (str_starts_with($arg, '--model=')) {
        $modelSelector = trim(substr($arg, strlen('--model=')));
        continue;
    }
    if (str_starts_with($arg, '--user-id=')) {
        $rawId = trim(substr($arg, strlen('--user-id=')));
        $userId = is_numeric($rawId) ? (int) $rawId : null;
        continue;
    }
    if (!str_starts_with($arg, '--') && $taskName === null) {
        $taskName = trim($arg);
    }
}

if ($taskName !== null) {
    if (!isset($tasks[$taskName]) || !is_array($tasks[$taskName])) {
        fwrite(STDERR, sprintf("Nieznane zadanie: %s. Użyj --list, aby zobaczyć dostępne zadania.\n", $taskName));
        exit(1);
    }
    $taskDef = $tasks[$taskName];
    if ($prompt === null || $prompt === '') {
        $prompt = is_string($taskDef['prompt'] ?? null) ? trim($taskDef['prompt']) : '';
    }
    if ($modelSelector === null || $modelSelector === '') {
        $modelSelector = is_string($taskDef['model'] ?? null) ? trim($taskDef['model']) : null;
    }
}

if ($prompt === null || $prompt === '') {
    fwrite(STDERR, "Użycie: php bin/agent-run.php <zadanie> [--model=deepseek:deepseek-flash] [--user-id=1]\n");
    fwrite(STDERR, "   lub: php bin/agent-run.php --prompt=\"Dodaj w Todoist zadanie: ...\" [--model=...]\n");
    fwrite(STDERR, "   lub: php bin/agent-run.php --list\n");
    exit(1);
}

if ($userId === null || $userId <= 0) {
    /** @var PDO $pdo */
    $pdo = $container->get(PDO::class);
    $ownerId = $pdo->query("SELECT id FROM users WHERE role = 'admin' ORDER BY id ASC LIMIT 1")->fetchColumn();
    if ($ownerId === false) {
        $ownerId = $pdo->query('SELECT id FROM users ORDER BY id ASC LIMIT 1')->fetchColumn();
    }
    $userId = $ownerId !== false ? (int) $ownerId : 1;
}

$selector = $modelSelector ?: 'deepseek:deepseek-flash';
if ((new ModelSelector($selector))->isRegistry()) {
    /** @var ChatModelRegistryInterface $registry */
    $registry = $container->get(ChatModelRegistryInterface::class);
    $registered = $registry->resolve($selector);
    $client = $registry->clientFor($registered);
    $apiModel = $registered->idModel;
} else {
    /** @var OvhAiClient $client */
    $client = $container->get(OvhAiClient::class);
    $apiModel = $client->resolveModel($selector);
}

if (!$client instanceof AgentToolClientInterface) {
    fwrite(STDERR, "Wybrany model nie obsługuje wywołań narzędzi agenta.\n");
    exit(1);
}

/** @var AgentCliRunner $cliRunner */
$cliRunner = $container->get(AgentCliRunner::class);
$result = $cliRunner->runWithLock($client, $prompt, $apiModel, $userId);

echo $result['text']."\n";
exit($result['exit_code']);
