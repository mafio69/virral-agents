<?php

declare(strict_types=1);

use App\Infrastructure\AI\OvhAiClient;
use App\Infrastructure\Database\ConnectionFactory;
use App\Infrastructure\Database\MigrationRunner;
use App\Infrastructure\Mail\MailService;
use App\Repository\ChatRepository;
use App\Repository\TaskRepository;
use App\Repository\UserRepository;
use App\Service\AuthService;
use App\Service\ChatService;
use App\Service\TaskService;
use DI\ContainerBuilder;
use Mariusz\Logger\DualLogger;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;

return function (ContainerBuilder $containerBuilder) {
    $containerBuilder->addDefinitions([
        \App\Service\SessionAuthenticatorInterface::class => \DI\get(AuthService::class),
        \App\Controller\AuthController::class => \DI\autowire()->constructorParameter(
            'environment',
            \DI\factory(fn (ContainerInterface $c) => $c->get('settings')['environment'] ?? 'prod'),
        )->constructorParameter('clientIp', \DI\get(\App\Http\ClientIpResolver::class)),
        \App\Http\ClientIpResolver::class => fn (ContainerInterface $c) => new \App\Http\ClientIpResolver(
            $c->get('settings')['trusted_proxies'] ?? [],
        ),
        \App\Service\ModelCatalogInterface::class => \DI\autowire(\App\Service\ModelCatalogService::class),
        \App\Infrastructure\DataProtection\DataCipherInterface::class => function (ContainerInterface $c) {
            $settings = $c->get('settings');
            $value = $settings['user_data']['key'];
            if ($value !== '' && hash_equals(strtolower($settings['ai_registry']['key']), strtolower($value))) {
                throw new \App\Exception\DataProtectionException(\App\Exception\DataProtectionException::KEY_REUSED);
            }
            return new \App\Infrastructure\DataProtection\SodiumDataCipher($value);
        },
        DualLogger::class => function (ContainerInterface $c) {
            $config = $c->get('settings')['logger'];

            return DualLogger::create(
                logDir: $config['log_dir'],
                minLevel: $config['min_level'] ?? 'info',
                dateFormat: $config['date_format'] ?? 'Y-m-d H:i:s',
                timezone: $config['timezone'] ?? 'Europe/Warsaw',
            );
        },
        LoggerInterface::class => fn (ContainerInterface $c) => $c->get(DualLogger::class),
        PDO::class => function (ContainerInterface $c) {
            $settings = $c->get('settings')['db'];

            return (new ConnectionFactory($settings['path']))->create();
        },
        MigrationRunner::class => function (ContainerInterface $c) {
            return new MigrationRunner($c->get(PDO::class));
        },
        OvhAiClient::class => function (ContainerInterface $c) {
            $config = $c->get('settings')['ovh_ai'];

            return new OvhAiClient(
                url: $config['url'],
                token: $config['token'],
                model: $config['model'],
                timeout: $config['timeout'] ?? 300,
            );
        },
        \App\Infrastructure\AI\ChatModelRegistryInterface::class => function (ContainerInterface $c) {
            $zai = $c->get('settings')['zai'] ?? [];
            $key = $zai['key'] ?? '';
            $baseUrl = \App\Infrastructure\AI\ZaiEndpointPolicy::resolveConfiguredBaseUri($zai['base_url'] ?? '');
            $legacy = new \App\Infrastructure\AI\ZaiChatModelRegistry(
                $c->get(\App\Repository\AiModelRepository::class),
                static fn () => $c->get(\App\Infrastructure\AI\AiClientFactoryInterface::class),
                catalogue: new \App\Infrastructure\AI\ZaiModelCatalogue(
                    cachePath: dirname(__DIR__).'/var/cache/zai-models.json',
                ),
                environmentClient: ($key !== '' && $baseUrl !== null) ? new \App\Infrastructure\AI\OpenAiCompatClient(
                    $baseUrl,
                    $key,
                    'glm-5.3',
                ) : null,
            );
            return new \App\Infrastructure\AI\ProviderRegistry($legacy, [
                'google' => new \App\Infrastructure\AI\GeminiProvider(new \App\Infrastructure\AI\ProviderTransport(
                    'https://generativelanguage.googleapis.com/v1beta/',
                    $c->get('settings')['google']['key'] ?? '',
                    authHeader: 'x-goog-api-key',
                    authPrefix: '',
                )),
                'anthropic' => new \App\Infrastructure\AI\AnthropicProvider(new \App\Infrastructure\AI\ProviderTransport(
                    'https://api.anthropic.com/v1/',
                    $c->get('settings')['anthropic']['key'] ?? '',
                    authHeader: 'x-api-key',
                    authPrefix: '',
                    headers: ['anthropic-version' => '2023-06-01'],
                )),
                'openai' => new \App\Infrastructure\AI\OpenAiProvider(new \App\Infrastructure\AI\ProviderTransport(
                    'https://api.openai.com/v1/',
                    $c->get('settings')['openai']['key'] ?? '',
                )),
                'openrouter' => new \App\Infrastructure\AI\OpenRouterProvider(new \App\Infrastructure\AI\ProviderTransport(
                    \App\Infrastructure\AI\OpenRouterProvider::BASE_URI,
                    $c->get('settings')['openrouter']['key'] ?? '',
                ), \App\Infrastructure\AI\OpenRouterProvider::allowedModels($c->get('settings')['openrouter']['models'] ?? '')),
                'deepseek' => new \App\Infrastructure\AI\DeepSeekProvider(new \App\Infrastructure\AI\ProviderTransport(
                    $c->get('settings')['deepseek']['base_url'] ?? \App\Infrastructure\AI\DeepSeekProvider::BASE_URI,
                    $c->get('settings')['deepseek']['key'] ?? '',
                )),
            ], cacheDir: dirname(__DIR__).'/var/cache');
        },
        \App\Infrastructure\AI\AiClientFactoryInterface::class => function (ContainerInterface $c) {
            $keyValue = $c->get('settings')['ai_registry']['key'];
            if (!preg_match('/^[a-fA-F0-9]{64}$/D', $keyValue)) {
                throw new \App\Exception\AiConnectionException('missing_configuration');
            }
            $key = new \App\Infrastructure\Secrets\SecretKey($keyValue);
            $service = new \App\Infrastructure\Secrets\SecretService(
                new \App\Infrastructure\Secrets\SecretEncryptor($key),
                new \App\Infrastructure\Secrets\SecretDecryptor($key),
            );
            return new \App\Infrastructure\AI\AiClientFactory(
                new \App\Repository\AiProviderRepository($c->get(PDO::class), $service),
                $c->get(\App\Repository\AiUrlRepository::class),
                $service,
            );
        },
        MailService::class => function (ContainerInterface $c) {
            $dsn = $c->get('settings')['mail']['dsn'];

            return new MailService($dsn);
        },
        \App\Service\AiProviderService::class => function (ContainerInterface $c) {
            $key = new \App\Infrastructure\Secrets\SecretKey($c->get('settings')['ai_registry']['key']);
            $secretService = new \App\Infrastructure\Secrets\SecretService(
                new \App\Infrastructure\Secrets\SecretEncryptor($key),
                new \App\Infrastructure\Secrets\SecretDecryptor($key),
            );

            return new \App\Service\AiProviderService(
                new \App\Repository\AiProviderRepository($c->get(PDO::class), $secretService),
                $c->get(\App\Repository\AiModelRepository::class),
                $c->get(\App\Repository\AiUrlRepository::class),
                $c->get(LoggerInterface::class),
            );
        },
        \App\Repository\LoginAttemptRepositoryInterface::class => fn (ContainerInterface $c) => new \App\Repository\LoginAttemptRepository($c->get(PDO::class)),
        \App\Service\LoginAttemptLimiterInterface::class => fn (ContainerInterface $c) => new \App\Service\LoginAttemptLimiter(
            $c->get(\App\Repository\LoginAttemptRepositoryInterface::class),
            $c->get(\App\Infrastructure\DataProtection\DataCipherInterface::class),
        ),
        \App\Service\PasswordResetLimiter::class => fn (ContainerInterface $c) => new \App\Service\PasswordResetLimiter(
            $c->get(\App\Repository\LoginAttemptRepositoryInterface::class),
            $c->get(\App\Infrastructure\DataProtection\DataCipherInterface::class),
        ),
        AuthService::class => function (ContainerInterface $c) {
            return new AuthService(
                userRepository: $c->get(UserRepository::class),
                mailService: $c->get(MailService::class),
                appUrl: $c->get('settings')['app_url'],
                logger: $c->get(LoggerInterface::class),
                loginLimiter: $c->get(\App\Service\LoginAttemptLimiterInterface::class),
                passwordResetLimiter: $c->get(\App\Service\PasswordResetLimiter::class),
            );
        },
        \App\Observability\LangfuseTrace::class => function (ContainerInterface $c) {
            $config = $c->get('settings')['langfuse'] ?? [];
            return new \App\Observability\LangfuseTrace(
                http: new \GuzzleHttp\Client(),
                logger: $c->get(LoggerInterface::class),
                host: $config['host'] ?? null,
                publicKey: $config['public_key'] ?? null,
                secretKey: $config['secret_key'] ?? null,
                enabled: (bool) ($config['enabled'] ?? false),
            );
        },
        \App\Repository\ChatUsageRepository::class => fn (ContainerInterface $c) => new \App\Repository\ChatUsageRepository($c->get(PDO::class)),
        ChatService::class => function (ContainerInterface $c) {
            return new ChatService(
                chatRepository: $c->get(ChatRepository::class),
                ovhAiClient: $c->get(OvhAiClient::class),
                modelRegistry: $c->get(\App\Infrastructure\AI\ChatModelRegistryInterface::class),
                logger: $c->get(LoggerInterface::class),
                replyGenerator: $c->get(\App\Service\ChatReplyGeneratorInterface::class),
                imageValidator: $c->get(\App\Service\ChatImageValidator::class),
                modelCatalog: $c->get(\App\Service\ModelCatalogService::class),
                research: $c->get(\App\Service\ResearchServiceInterface::class),
                researchReply: $c->get(\App\Service\ResearchReplyGeneratorInterface::class),
                historyCompactor: new \App\Service\HistoryCompactor((int) ($c->get('settings')['chat']['context_recent_turns'] ?? \App\Service\HistoryCompactor::DEFAULT_RECENT_TURNS)),
                langfuse: $c->get(\App\Observability\LangfuseTrace::class),
                chatUsageRepository: $c->get(\App\Repository\ChatUsageRepository::class),
                agentRunner: $c->get(\App\Service\AgentRunner::class),
                agentApprovalRepository: $c->get(\App\Repository\AgentApprovalRepository::class),
                agentAuditRepository: $c->get(\App\Repository\AgentAuditRepository::class),
                agentAllowedProviders: is_array($c->get('settings')['agent']['allowed_providers'] ?? null)
                    ? array_values($c->get('settings')['agent']['allowed_providers'])
                    : ['anthropic', 'google', 'openai'],
                agentMemoryRepository: $c->get(\App\Repository\AgentMemoryRepository::class),
                agentBudgetRepository: $c->get(\App\Repository\AgentBudgetRepository::class),
            );
        },
        \App\Infrastructure\Search\SearchClientInterface::class => function (ContainerInterface $c) {
            $search = $c->get('settings')['search'];
            return new \App\Infrastructure\Search\McpSearchClient($search['mcp_url'], token: $search['mcp_token'] ?? '');
        },
        \App\Infrastructure\Tools\TodoistFindTasksTool::class => function (ContainerInterface $c) {
            $key = $c->get('settings')['todoist']['key'] ?? '';
            return new \App\Infrastructure\Tools\TodoistFindTasksTool($key);
        },
        \App\Infrastructure\Tools\TodoistAddTaskTool::class => function (ContainerInterface $c) {
            $key = $c->get('settings')['todoist']['key'] ?? '';
            return new \App\Infrastructure\Tools\TodoistAddTaskTool($key);
        },
        \App\Infrastructure\Tools\HomeAssistantPolicy::class => function (ContainerInterface $c) {
            $ha = $c->get('settings')['ha'] ?? [];
            return new \App\Infrastructure\Tools\HomeAssistantPolicy(
                readEntities: is_array($ha['read_entities'] ?? null) ? array_values($ha['read_entities']) : [],
                writeServices: is_array($ha['write_services'] ?? null) ? array_values($ha['write_services']) : [],
                writeEntities: is_array($ha['write_entities'] ?? null) ? array_values($ha['write_entities']) : [],
            );
        },
        \App\Infrastructure\Tools\HomeAssistantGetStateTool::class => function (ContainerInterface $c) {
            $ha = $c->get('settings')['ha'] ?? [];
            return new \App\Infrastructure\Tools\HomeAssistantGetStateTool(
                baseUrl: (string) ($ha['url'] ?? ''),
                token: (string) ($ha['token'] ?? ''),
                policy: $c->get(\App\Infrastructure\Tools\HomeAssistantPolicy::class),
            );
        },
        \App\Infrastructure\Tools\HomeAssistantCallServiceTool::class => function (ContainerInterface $c) {
            $ha = $c->get('settings')['ha'] ?? [];
            return new \App\Infrastructure\Tools\HomeAssistantCallServiceTool(
                baseUrl: (string) ($ha['url'] ?? ''),
                token: (string) ($ha['token'] ?? ''),
                policy: $c->get(\App\Infrastructure\Tools\HomeAssistantPolicy::class),
            );
        },
        \App\Infrastructure\Tools\CalendarListEventsTool::class => function (ContainerInterface $c) {
            $calendar = $c->get('settings')['calendar'] ?? [];
            $tz = (string) ($c->get('settings')['logger']['timezone'] ?? 'Europe/Warsaw');
            return new \App\Infrastructure\Tools\CalendarListEventsTool(
                icsUrls: (string) ($calendar['ics_urls'] ?? ''),
                timezone: $tz,
            );
        },
        \App\Infrastructure\Mail\MailReaderInterface::class => function (ContainerInterface $c) {
            $gmail = $c->get('settings')['gmail'] ?? [];
            return new \App\Infrastructure\Mail\ImapReadOnlyClient(
                host: (string) ($gmail['host'] ?? 'imap.gmail.com'),
                port: (int) ($gmail['port'] ?? 993),
                user: (string) ($gmail['user'] ?? ''),
                password: (string) ($gmail['password'] ?? ''),
            );
        },
        \App\Service\MailPriorityClassifier::class => function (ContainerInterface $c) {
            $triage = $c->get('settings')['mail_triage'] ?? [];
            return new \App\Service\MailPriorityClassifier(
                urgentDomains: is_array($triage['urgent_domains'] ?? null) ? array_values($triage['urgent_domains']) : ['gov.pl', 'zus.pl', 'epuap.gov.pl'],
                urgentLabels: is_array($triage['urgent_labels'] ?? null) ? array_values($triage['urgent_labels']) : ['Urząd', 'ZUS', 'US', 'Pilne'],
                peopleLabels: is_array($triage['people_labels'] ?? null) ? array_values($triage['people_labels']) : ['Ludzie', 'Kontakty', 'Ważne'],
                paymentLabels: is_array($triage['payment_labels'] ?? null) ? array_values($triage['payment_labels']) : ['Płatności', 'Faktury', 'Subskrypcje'],
                knownContacts: is_array($triage['known_contacts'] ?? null) ? array_values($triage['known_contacts']) : [],
            );
        },
        \App\Infrastructure\Tools\MailListRecentTool::class => fn (ContainerInterface $c) => new \App\Infrastructure\Tools\MailListRecentTool(
            $c->get(\App\Infrastructure\Mail\MailReaderInterface::class),
            $c->get(\App\Service\MailPriorityClassifier::class),
        ),
        \App\Infrastructure\Tools\MailReadTool::class => fn (ContainerInterface $c) => new \App\Infrastructure\Tools\MailReadTool(
            $c->get(\App\Infrastructure\Mail\MailReaderInterface::class),
        ),
        \App\Infrastructure\Tools\ToolRegistry::class => function (ContainerInterface $c) {
            $tools = [
                new \App\Infrastructure\Tools\WebSearchTool($c->get(\App\Infrastructure\Search\SearchClientInterface::class)),
                new \App\Infrastructure\Tools\WebFetchTool($c->get(\App\Infrastructure\Search\WebPageFetcherInterface::class)),
            ];
            $todoistFind = $c->get(\App\Infrastructure\Tools\TodoistFindTasksTool::class);
            if ($todoistFind->isConfigured()) {
                $tools[] = $todoistFind;
            }
            $todoistAdd = $c->get(\App\Infrastructure\Tools\TodoistAddTaskTool::class);
            if ($todoistAdd->isConfigured()) {
                $tools[] = $todoistAdd;
            }
            $haGet = $c->get(\App\Infrastructure\Tools\HomeAssistantGetStateTool::class);
            if ($haGet->isConfigured()) {
                $tools[] = $haGet;
            }
            $haCall = $c->get(\App\Infrastructure\Tools\HomeAssistantCallServiceTool::class);
            if ($haCall->isConfigured()) {
                $tools[] = $haCall;
            }
            $calendarTool = $c->get(\App\Infrastructure\Tools\CalendarListEventsTool::class);
            if ($calendarTool->isConfigured()) {
                $tools[] = $calendarTool;
            }
            $mailList = $c->get(\App\Infrastructure\Tools\MailListRecentTool::class);
            if ($mailList->isConfigured()) {
                $tools[] = $mailList;
            }
            $mailRead = $c->get(\App\Infrastructure\Tools\MailReadTool::class);
            if ($mailRead->isConfigured()) {
                $tools[] = $mailRead;
            }
            $tools[] = $c->get(\App\Infrastructure\Tools\AgentMemorySaveTool::class);
            return new \App\Infrastructure\Tools\ToolRegistry($tools);
        },
        \App\Repository\AgentMemoryRepository::class => function (ContainerInterface $c) {
            return new \App\Repository\AgentMemoryRepository(
                $c->get(PDO::class),
                $c->get(\App\Infrastructure\DataProtection\DataCipherInterface::class),
            );
        },
        \App\Repository\AgentBudgetRepository::class => fn (ContainerInterface $c) => new \App\Repository\AgentBudgetRepository($c->get(PDO::class)),
        \App\Infrastructure\Tools\AgentMemorySaveTool::class => fn (ContainerInterface $c) => new \App\Infrastructure\Tools\AgentMemorySaveTool(
            $c->get(\App\Repository\AgentMemoryRepository::class),
        ),
        \App\Repository\AgentApprovalRepository::class => function (ContainerInterface $c) {
            return new \App\Repository\AgentApprovalRepository(
                $c->get(PDO::class),
                $c->get(\App\Infrastructure\DataProtection\DataCipherInterface::class),
            );
        },
        \App\Repository\AgentAuditRepository::class => function (ContainerInterface $c) {
            return new \App\Repository\AgentAuditRepository(
                $c->get(PDO::class),
                $c->get(\App\Infrastructure\DataProtection\DataCipherInterface::class),
            );
        },
        \App\Service\ApprovalPolicy::class => function (ContainerInterface $c) {
            $agent = $c->get('settings')['agent'] ?? [];
            return new \App\Service\ApprovalPolicy(
                dailyWriteLimit: (int) ($agent['daily_write_limit'] ?? \App\Service\ApprovalPolicy::DEFAULT_DAILY_WRITE_LIMIT),
                auditRepository: $c->get(\App\Repository\AgentAuditRepository::class),
            );
        },
        \App\Service\AgentRunner::class => function (ContainerInterface $c) {
            $agent = $c->get('settings')['agent'] ?? [];
            return new \App\Service\AgentRunner(
                registry: $c->get(\App\Infrastructure\Tools\ToolRegistry::class),
                maxIterations: (int) ($agent['max_iterations'] ?? \App\Service\AgentRunner::DEFAULT_MAX_ITERATIONS),
                dailyTokenBudget: (int) ($agent['daily_token_budget'] ?? \App\Service\AgentRunner::DEFAULT_DAILY_TOKEN_BUDGET),
                usageRepository: $c->get(\App\Repository\ChatUsageRepository::class),
                logger: $c->get(LoggerInterface::class),
                approvalPolicy: $c->get(\App\Service\ApprovalPolicy::class),
                approvalRepository: $c->get(\App\Repository\AgentApprovalRepository::class),
                auditRepository: $c->get(\App\Repository\AgentAuditRepository::class),
                memoryRepository: $c->get(\App\Repository\AgentMemoryRepository::class),
                budgetRepository: $c->get(\App\Repository\AgentBudgetRepository::class),
                researchMaxIterations: (int) ($agent['research_max_iterations'] ?? \App\Service\AgentRunner::DEFAULT_RESEARCH_MAX_ITERATIONS),
            );
        },
        \App\Infrastructure\Approval\TelegramApprovalGateway::class => function (ContainerInterface $c) {
            $telegram = $c->get('settings')['telegram'] ?? [];
            return new \App\Infrastructure\Approval\TelegramApprovalGateway(
                botToken: (string) ($telegram['bot_token'] ?? ''),
                ownerChatId: (string) ($telegram['chat_id'] ?? ''),
                logger: $c->get(LoggerInterface::class),
            );
        },
        \App\Infrastructure\Approval\ApprovalGatewayInterface::class => \DI\get(\App\Infrastructure\Approval\TelegramApprovalGateway::class),
        \App\Service\AgentCliRunner::class => function (ContainerInterface $c) {
            $agent = $c->get('settings')['agent'] ?? [];
            return new \App\Service\AgentCliRunner(
                agentRunner: $c->get(\App\Service\AgentRunner::class),
                approvalGateway: $c->get(\App\Infrastructure\Approval\ApprovalGatewayInterface::class),
                lockFilePath: (string) ($agent['cli_lock_file'] ?? (dirname(__DIR__).'/var/cache/agent-run.lock')),
                approvalTimeoutSeconds: (int) ($agent['approval_timeout_seconds'] ?? \App\Infrastructure\Approval\TelegramApprovalGateway::DEFAULT_TIMEOUT_SECONDS),
                logger: $c->get(LoggerInterface::class),
            );
        },
        \App\Service\ChatReplyGeneratorInterface::class => function (ContainerInterface $c) {
            return new \App\Service\ChatReplyGenerator(
                $c->get(\App\Infrastructure\Search\SearchClientInterface::class),
                $c->get(LoggerInterface::class),
                $c->get(\App\Service\AgentRunner::class),
            );
        },
        \App\Service\SearchDiagnosticsInterface::class => function (ContainerInterface $c) {
            return new \App\Service\SearchDiagnostics($c->get(\App\Infrastructure\Search\SearchClientInterface::class), $c->get('settings')['search']['mcp_url']);
        },
        \App\Repository\ResearchRepositoryInterface::class => fn (ContainerInterface $c) => new \App\Repository\ResearchRepository($c->get(PDO::class), $c->get(\App\Infrastructure\DataProtection\DataCipherInterface::class)),
        \App\Infrastructure\Search\WebPageFetcherInterface::class => fn (ContainerInterface $c) => new \App\Infrastructure\Search\PublicWebPageFetcher(
            userAgent: $c->get('settings')['research']['fetch_user_agent'] ?? 'VirralAgents-Research/1.0',
            acceptLanguage: $c->get('settings')['research']['fetch_accept_language'] ?? '',
        ),
        \App\Service\ResearchServiceInterface::class => fn (ContainerInterface $c) => new \App\Service\ResearchService($c->get(\App\Repository\ResearchRepositoryInterface::class), $c->get(ChatRepository::class), $c->get(\App\Infrastructure\Search\SearchClientInterface::class), $c->get(\App\Infrastructure\Search\WebPageFetcherInterface::class)),
        \App\Service\ResearchReplyGeneratorInterface::class => fn (ContainerInterface $c) => new \App\Service\ResearchReplyGenerator(
            $c->get(\App\Service\ResearchServiceInterface::class),
            $c->get(\App\Service\ChatReplyGeneratorInterface::class),
            $c->get(\App\Service\AgentRunner::class),
        ),
        \App\Controller\ChatController::class => function (ContainerInterface $c) {
            return new \App\Controller\ChatController(
                $c->get(\App\Mapper\Chat\CreateChatInputMapper::class),
                $c->get(\App\Mapper\Chat\AddChatMessageInputMapper::class),
                $c->get(ChatService::class),
                $c->get(\App\Service\ModelCatalogService::class),
                $c->get(\App\Service\SearchDiagnosticsInterface::class),
                $c->get(\App\Service\ResearchServiceInterface::class),
            );
        },
        TaskService::class => function (ContainerInterface $c) {
            return new TaskService(
                taskRepository: $c->get(TaskRepository::class),
                logger: $c->get(LoggerInterface::class),
            );
        },
    ]);
};
