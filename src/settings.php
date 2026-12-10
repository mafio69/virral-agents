<?php

declare(strict_types=1);

use DI\ContainerBuilder;

return function (ContainerBuilder $containerBuilder) {
    // HTTP and CLI share the same local configuration source. Existing process
    // values take precedence; encrypted values still require external decryption.
    \Dotenv\Dotenv::createImmutable(dirname(__DIR__))->safeLoad();
    $settings = require __DIR__.'/../config/app.php';
    $sensitiveValue = static function (string $name, string $fallback = ''): string {
        // Środowisko procesu ma pierwszeństwo przed zaszyfrowanym wpisem z pliku.
        $candidates = [getenv($name), $_ENV[$name] ?? null, $_SERVER[$name] ?? null];
        foreach ($candidates as $value) {
            if (is_string($value) && trim($value) !== '' && !str_starts_with($value, 'encrypted:')) {
                return $value;
            }
        }
        return $fallback;
    };

    $settings['environment'] = $sensitiveValue('APP_ENV', $settings['environment']);
    // Email links (reset/verify) must reach the published address. APP_URL overrides the whole URL
    // (e.g. a production domain); otherwise it defaults to localhost plus APP_PORT.
    $appPort = $sensitiveValue('APP_PORT', '8181');
    $settings['app_url'] = rtrim($sensitiveValue('APP_URL', 'http://localhost:'.$appPort), '/');
    $settings['user_data'] = ['key' => $sensitiveValue('USER_DATA_KEY')];
    $settings['ai_registry'] = ['key' => $sensitiveValue('DB_HASH')];
    $settings['zai'] = [
        'key' => $sensitiveValue('ZAI_API_KEY'),
        'base_url' => $sensitiveValue('ZAI_BASE_ENDPOINT'),
    ];
    $settings['openai'] = ['key' => $sensitiveValue('OPEN_AI_KEY')];
    $settings['anthropic'] = ['key' => $sensitiveValue('ANTHROPIC_API_KEY')];
    $settings['google'] = ['key' => $sensitiveValue('GEMINI_KEY')];
    $settings['openrouter'] = ['key' => $sensitiveValue('OPENROUTER_API_KEY'), 'models' => $sensitiveValue('OPENROUTER_MODELS')];
    // DEEPSEEK_BASE_URL is optional; the trailing slash is normalized for Guzzle base_uri resolution.
    $settings['deepseek'] = [
        'key' => $sensitiveValue('DEEPSEEK_API_KEY'),
        'base_url' => rtrim($sensitiveValue('DEEPSEEK_BASE_URL', \App\Infrastructure\AI\DeepSeekProvider::BASE_URI), '/').'/',
    ];
    $settings['langfuse'] = [
        'host' => $sensitiveValue('LANGFUSE_BASE_URL', 'https://cloud.langfuse.com'),
        'public_key' => $sensitiveValue('LANGFUSE_PUBLIC_KEY'),
        'secret_key' => $sensitiveValue('LANGFUSE_SECRET_KEY'),
        'enabled' => filter_var($sensitiveValue('LANGFUSE_ENABLED', 'false'), FILTER_VALIDATE_BOOLEAN),
    ];
    // The application runs in Docker; loopback here would point back to PHP-FPM.
    // Host-only installations can explicitly set MCP_SEARCH_URL to the host endpoint.
    $settings['search'] = [
        'mcp_url' => $sensitiveValue('MCP_SEARCH_URL', 'http://mcp-search:8000/mcp'),
        'mcp_token' => $sensitiveValue('MCP_AUTH_TOKEN', ''),
    ];
    $settings['todoist'] = [
        'key' => $sensitiveValue('TODOIST_API_KEY'),
    ];
    $settings['telegram'] = [
        'bot_token' => $sensitiveValue('TELEGRAM_BOT_TOKEN'),
        'chat_id' => $sensitiveValue('TELEGRAM_CHAT_ID'),
    ];
    $parseCsvList = static function (string $raw): array {
        if (trim($raw) === '') {
            return [];
        }
        $parts = preg_split('/[\r\n,]+/', $raw) ?: [];

        return array_values(array_filter(array_map('trim', $parts), static fn (string $v): bool => $v !== ''));
    };

    $haReadFromEnv = $parseCsvList($sensitiveValue('HA_READ_ENTITIES'));
    $haWriteServicesFromEnv = $parseCsvList($sensitiveValue('HA_WRITE_SERVICES'));
    $haWriteEntitiesFromEnv = $parseCsvList($sensitiveValue('HA_WRITE_ENTITIES'));

    $settings['ha'] = [
        ...($settings['ha'] ?? []),
        'url' => rtrim($sensitiveValue('HA_URL'), '/'),
        'token' => $sensitiveValue('HA_TOKEN'),
        'read_entities' => array_values(array_unique([
            ...(is_array($settings['ha']['read_entities'] ?? null) ? $settings['ha']['read_entities'] : []),
            ...$haReadFromEnv,
        ])),
        'write_services' => array_values(array_unique([
            ...(is_array($settings['ha']['write_services'] ?? null) ? $settings['ha']['write_services'] : []),
            ...$haWriteServicesFromEnv,
        ])),
        'write_entities' => array_values(array_unique([
            ...(is_array($settings['ha']['write_entities'] ?? null) ? $settings['ha']['write_entities'] : []),
            ...$haWriteEntitiesFromEnv,
        ])),
    ];
    $settings['calendar'] = [
        'ics_urls' => $sensitiveValue('CALENDAR_ICS_URLS'),
    ];
    $settings['gmail'] = [
        'host' => $sensitiveValue('GMAIL_IMAP_HOST', 'imap.gmail.com'),
        'port' => (int) $sensitiveValue('GMAIL_IMAP_PORT', '993'),
        'user' => $sensitiveValue('GMAIL_IMAP_USER'),
        'password' => $sensitiveValue('GMAIL_IMAP_PASSWORD'),
    ];
    $settings['ovh_ai']['token'] = $sensitiveValue('OVH_AI_ENDPOINTS_ACCESS_TOKEN');
    $settings['mail']['dsn'] = $sensitiveValue('MAIL_DSN', $settings['mail']['dsn']);
    $trustedProxies = $sensitiveValue('TRUSTED_PROXIES');
    if ($trustedProxies !== '') {
        $settings['trusted_proxies'] = array_values(array_filter(array_map('trim', explode(',', $trustedProxies))));
    }

    $containerBuilder->addDefinitions(['settings' => $settings]);
};
