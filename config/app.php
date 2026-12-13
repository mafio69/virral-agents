<?php

declare(strict_types=1);

// Zwykła konfiguracja aplikacji. Nie wpisuj tutaj kluczy, haseł ani prywatnych ścieżek.
// Sekrety są dołączane przez src/settings.php z istniejącego środowiska.
return [
    'displayErrorDetails' => false,
    'environment' => 'prod',
    'db' => [
        'path' => dirname(__DIR__).'/var/database/app.sqlite',
    ],
    'ovh_ai' => [
        'url' => 'https://oai.endpoints.kepler.ai.cloud.ovh.net/v1',
        'model' => 'Qwen3.6-27B',
        'timeout' => 300,
    ],
    'logger' => [
        'log_dir' => dirname(__DIR__).'/var/logs',
        'min_level' => 'info',
        'date_format' => 'Y-m-d H:i:s',
        'timezone' => 'Europe/Warsaw',
    ],
    'chat' => [
        // Ile ostatnich tur rozmowy trafia do modelu w całości; starsze tury
        // zostają jako przycięte wiadomości użytkownika (HistoryCompactor, T3.1).
        'context_recent_turns' => 8,
    ],
    'agent' => [
        // Zatwierdzone limity z docs/AGENT-PLAN.md (2026-12-05).
        'max_iterations' => 6,
        'research_max_iterations' => 8,
        'daily_token_budget' => 200000,
        'daily_write_limit' => 15,
        'approval_timeout_seconds' => 600,
        'cli_lock_file' => dirname(__DIR__).'/var/cache/agent-run.lock',
        // W zakładce Moi Agenci (/agents) dopuszczamy modele Claude (Anthropic), Google (Gemini) i OpenAI (ChatGPT).
        'allowed_providers' => ['anthropic', 'google', 'openai'],
        // Nazwane zadania uruchamiane przez php bin/agent-run.php <nazwa> (np. z crona).
        'tasks' => [
            'daily_brief' => [
                'prompt' => 'Sprawdź moje zadania na dziś w Todoist i przygotuj krótkie podsumowanie priorytetów.',
                'model' => 'deepseek:deepseek-flash',
            ],
        ],
    ],
    'ha' => [
        // Osobne białe listy odczytu i zapisu dla Home Assistant (docs/AGENT-PLAN.md).
        // Krytyczne domeny (lock.*, alarm_control_panel.*, shell_command.*, bramy w cover.*)
        // są twardo zablokowane w kodzie PHP niezależnie od tej konfiguracji.
        'read_entities' => [],
        'write_services' => [],
        'write_entities' => [],
    ],
    'mail_triage' => [
        // Programowa klasyfikacja priorytetów poczty (zero tokenów AI na sortowanie/odfiltrowanie szumu).
        'urgent_domains' => [
            'gov.pl',
            'zus.pl',
            'epuap.gov.pl',
            'podatki.gov.pl',
            'mf.gov.pl',
            'ms.gov.pl',
            'biznes.gov.pl',
            'ceidg.gov.pl',
        ],
        'urgent_labels' => ['Urząd', 'Urzędy', 'ZUS', 'US', 'Pilne', 'Gov'],
        'people_labels' => ['Ludzie', 'Kontakty', 'Rodzina', 'Klienci', 'Ważne'],
        'payment_labels' => ['Płatności', 'Platnosci', 'Faktury', 'Subskrypcje', 'Rachunki', 'Bank'],
        // Opcjonalna lista adresów z książki kontaktów (zawsze P2_PEOPLE).
        'known_contacts' => [],
    ],
    'research' => [
        // Nagłówki fetchera stron (E2.2): realistyczny UA omija blokady 403 portali,
        // Accept-Language jak w przeglądarce. Fetch pozostaje bez cookies i bez JS.
        'fetch_user_agent' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/140.0.0.0 Safari/537.36',
        'fetch_accept_language' => 'pl-PL,pl;q=0.9,en;q=0.8',
    ],
    // Reverse proxies whose X-Forwarded-For is trusted for the login limit (addresses or CIDR).
    // Empty: REMOTE_ADDR is used as is. Override with TRUSTED_PROXIES (comma-separated).
    'trusted_proxies' => [],
    'mail' => [
        // Publiczna konfiguracja lokalna, bez danych logowania.
        // DSN zawierający poświadczenia lub prywatny adres należy przekazać przez MAIL_DSN.
        'dsn' => 'smtp://localhost:1025',
    ],
];
