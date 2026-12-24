# REPO.md — mapa techniczna repozytorium

> **Cel:** skrócić wejście w projekt. Zapisuj tu tylko trwałe fakty: architekturę, sposób uruchamiania, istotne mechanizmy, świadome decyzje i pułapki. Dzięki temu agent lub programista nie musi ponownie przeszukiwać kodu ani powtarzać starych błędów.
>
> To nie jest instrukcja polityk ani dziennik prac: zasady pracy są w `AGENTS.md` / `GIT-FLOW.md`, bieżący stan w `STATUS.md`, przekazanie sesji w `HANDOFF.md`, a historia zmian w `CHANGELOG.md`.

## 1. Przeznaczenie

- **Problem rozwiązywany:** prywatny, wielodostawcowy czat AI z kontrolowanym (zatwierdzanym przez użytkownika) dostępem do WWW i szyfrowaną historią.
- **Główni użytkownicy:** właściciel instalacji i niewielka liczba kont z potwierdzonym e-mailem (polskojęzyczny UI).
- **Najważniejszy przepływ:** wiadomość (+ opcjonalny obraz / zatwierdzone wyszukanie / wybrane źródła) → `ChatService` → generator odpowiedzi → klient wybranego dostawcy AI → szyfrowany zapis pary wiadomości → odpowiedź JSON → render Markdown (DOMPurify).
- **Granice systemu:** serwer wyszukiwania MCP (repo `searxng`, kontener `mcp-search`) jest osobnym projektem; tutaj jest wyłącznie klient. Brak własnego modelu AI, brak płatności, brak publicznej rejestracji bez e-maila. Moduł zadań (`/api/tasks`) to prosty CRUD poboczny.

## 2. Uruchamianie

| Cel | Polecenie | Istotna uwaga |
|---|---|---|
| Instalacja | `composer install` | PHP ^8.4 z `pdo_sqlite`, `sodium`; lokalnie bywa 8.5, CI używa 8.4 |
| Development | `./dev-start.sh` | Compose, `APP_ENV=dev`, poczta przez `MAIL_DSN` (zewnętrzny `mail-trap.dom`), uruchamia też wyszukiwarkę przez `SEARCH_COMPOSE_FILE_DEV` / `COMPOSE_FILE_PATH` z `.env`; rootless Docker automatycznie ustawia `APP_UID=0:0`; Nginx binduje domyślnie `127.0.0.1:${APP_PORT:-8181}` |
| Produkcja (lokalnie) | `./prod-start.sh` | wymusza `APP_ENV=prod`; `--dry-run` tylko wypisuje komendy |
| Autodeploy (prod) | `.github/workflows/deploy.yml` → `bin/deploy-prod.sh` | po zielonym `Tests` na `master`, przez Tailscale OAuth (`tag:ci`) + SSH: `git pull --ff-only`, warunkowy `composer install`, `docker compose up -d --force-recreate`, healthcheck HTTP 200; szczegóły `docs/DEPLOY.md` |
| Migracje | automatycznie w `docker/start-app.sh` (`php bin/migrate.php`) | błąd migracji blokuje start FPM; poza Compose operator uruchamia migrator ręcznie |
| Testy kompletne | `composer check-all` | formatter (dry-run) + PHPUnit + testy UI Node; musi przejść przed commitem |
| Walidacja Composer | `composer validate --strict --no-check-publish` | tak samo jak w GitHub Actions |
| E2E (opcjonalnie) | `npm run test:e2e` / `npm run test:local` | Playwright + testowy Mailpit `mail-trap.dom`; szczegóły `docs/E2E.md` |
| Build | brak | frontend to statyczne moduły ES w `public/ui`, bez bundlera |

Sekrety (klucze dostawców, `USER_DATA_KEY`, `DB_HASH`, `MAIL_DSN`) trafiają do kontenera wyłącznie przez zmienne Compose → `docker/php-fpm-env.conf`. Nie wpisuj ich do `config/app.php` ani dokumentacji.

## 3. Architektura

```text
przeglądarka: public/ui/landing.html, public/ui/chat.html (+ moduły public/ui/chat/*.js)
        ↓  fetch JSON, cookie HttpOnly / Bearer
Nginx :8181 → PHP-FPM: public/index.php (Slim 4, PHP-DI)
        ↓  src/routes.php → AuthMiddleware → Controller → Mapper → DTO
Service: AuthService, ChatService, ChatReplyGenerator, ResearchService, ModelCatalogService, TaskService
        ↓
Repository (ProtectedStore, szyfrowanie pól) → SQLite var/database/app.sqlite
Infrastructure: AI providers (OVH, Z.ai, OpenAI, Anthropic, Gemini), McpSearchClient → mcp-search:8000,
                PublicWebPageFetcher → publiczne strony, MailService → SMTP
```

| Obszar | Lokalizacja | Odpowiedzialność |
|---|---|---|
| Wejście aplikacji | `public/index.php`, `src/settings.php`, `src/dependencies.php`, `src/middleware.php` | konfiguracja, DI, sprawdzenie gotowości bazy (bez migracji), obsługa błędów |
| Interfejs / API | `src/routes.php`, `src/Controller/*`, `src/Mapper/*`, `src/Middleware/AuthMiddleware.php` | cienkie kontrolery; walidacja wejścia w mapperach |
| Obsługa błędów | `src/middleware.php`, `src/Exception/*` | kontroler: dane → mapper → DTO → serwis → odpowiedź, bez try/catch; serwisy i mappery rzucają wyjątki, jeden wspólny catch mapuje je na kody: walidacja 422, 401, 404, 405 (+`Allow`), 429, 403 (e-mail), AI 503 + `X-AI-Error`, `ServiceUnavailableException` 503, reszta 500 bez szczegółów |
| Logika domenowa | `src/Service/*` | rozmowy, wybór modelu, generowanie odpowiedzi, badanie źródeł, konto |
| Dane | `src/Repository/*`, `src/Infrastructure/Database/*`, `src/Infrastructure/DataProtection/*` | SQLite przez PDO, migracje idempotentne, szyfrowanie pól |
| Integracje | `src/Infrastructure/AI/*`, `src/Infrastructure/Search/*`, `src/Infrastructure/Mail/*` | dostawcy AI, MCP, fetch stron, poczta |
| Frontend | `public/ui/chat/*.js`, `public/ui/theme.css`, `public/ui/lib/*` | stan czatu (`chat-controller.js`), transport (`chat-api.js`), badanie (`chat-research*.js`) |
| CLI | `bin/*.php` | migracje, ochrona danych, reset hasła, diagnostyka MCP |
| Testy | `tests/*.php`, `tests/ui/*.test.mjs`, `tests/e2e/`, `tests/browser/` | PHPUnit z SQLite w pamięci i atrapami HTTP; Node test runner; Playwright; routery atrap do testów ręcznych |

## 4. Mechanizmy krytyczne

| Mechanizm | Jak działa | Gdzie szukać |
|---|---|---|
| Autoryzacja | `SessionTokenResolver` (Bearer ma pierwszeństwo przed cookie) → `AuthMiddleware` ustawia atrybut `userId`; sesja wymaga potwierdzonego e-maila. Katalog modeli/połączeń jest publiczny | `src/Http`, `src/Middleware`, `AuthService` |
| Szyfrowanie danych | `ProtectedStore` szyfruje pola z `ProtectedFields` i wiąże szyfrogram z tabelą/polem/ID/właścicielem; bez `USER_DATA_KEY` lub znacznika migracji aplikacja zwraca 503 | `src/Infrastructure/DataProtection`, `docs/Rozwój/OCHRONA_DANYCH.md` |
| Wybór modelu | `ModelSelector` rozdziela `provider:model`; rozmowa jest związana z dostawcą — zmiana dostawcy wymaga nowej rozmowy (historia nie jest przekazywana innemu dostawcy) | `src/Dto/Chat/ModelSelector.php`, `ProviderRegistry` |
| Zapis odpowiedzi | wiadomość użytkownika jest zapisywana **przed** wywołaniem AI; po błędzie UI odczytuje rozmowę zamiast ponownie wysyłać POST (ochrona przed duplikatem) | `ChatService::addMessage`, `chat-controller.js` |
| Kompakt historii | `HistoryCompactor` (T3.1): ostatnie `context_recent_turns` tur (domyślnie 8, `config/app.php` → DI) trafia do modelu w całości; starsze tury tylko jako wiadomości użytkownika przycięte do 300 znaków (bez obrazów), starsze odpowiedzi AI i mechaniczne notice wypadają; reguły `kind != message` i obrazów w oknie ostatnim zachowane; tura liczy się od wiadomości użytkownika | `src/Service/HistoryCompactor.php`, `ChatService::historyForModel` |
| Zgoda na WWW (ASK) | każde wyszukanie i fetch wymaga jawnej decyzji; zgoda jest jednorazowa i nie przechodzi na kolejną wiadomość; model nie może sam uruchomić sieci (prośby AI tworzą tylko oczekującą decyzję) | `ResearchService`, `ChatReplyGenerator`, `chat-search.js` |
| Wyszukiwanie zaawansowane | `SearchQuery` (query, `must_have`, `exclude`, `exact_phrase`, `sites`) + `SearchQueryBuilder` składają jeden string `query +słowo -słowo "fraza" site:domena` przed wywołaniem MCP; filtrami można ograniczyć wyszukiwanie z UI (chipy „Bez / Musi zawierać" + „Więcej opcji" w `SearchFilters`, doklejane przez `ResearchPanel` do `/api/research/actions`), z `search` w POST messages i z kontraktu modeli (`WebTools::definitions` web_search); model i JSON wyników widzą zapytanie złożone, karta zgody pokazuje filtry po polsku; operatorów nie da się wstrzyknąć (token nie zaczyna się od `-`/`+`, bez cudzysłowów) | `src/Dto/Chat/SearchQuery.php`, `SearchQueryBuilder.php`, `WebTools.php`, `chat-search-filters.js`, `describeSearchFilters` w `chat-search.js` |
| Fetch stron | tylko publiczny IPv4 (ochrona SSRF, połączenie przypięte do IP), HTML/tekst, maks. 3 przekierowania (każdy hop: walidacja adresu, świeże DNS, publiczny IPv4, zakaz https→http), bez cookies i JS. Treść z pierwszego `main`/`article`/`[role="main"]` (fallback `body`); usuwane `script/style/noscript/iframe/svg/form/head/nav/footer/aside/header/figure` i banery zgód (`cookie|cookies|consent|gdpr|cmp` w `id`/`class`); cięcie 16 000 znaków na granicy akapitu. Błąd ma kod z zamkniętej listy `SearchException::FETCH_REASONS` (etap `fetch`), zapisywany w `page.reason`, widoczny w UI i w evidence dla modelu; nigdy treść odpowiedzi serwera | `PublicWebPageFetcher`, `PublicWebUrl`, `chat-research.js` |
| Migracje | `bin/migrate.php` przed startem FPM; HTTP tylko `assertReady`. Inicjalizacja szyfrowania automatyczna wyłącznie dla pustej bazy | `docker/start-app.sh`, `DatabaseInitializer`, `MigrationRunner` |
| Błędy dostawców | UI pokazuje komunikaty z zamkniętej listy kodów (`X-AI-Error`), nigdy treści odpowiedzi dostawcy ani wyjątków. Pusta odpowiedź: `output_limit` gdy dostawca zakończył na limicie wyjścia (modele rozumujące + duży kontekst źródeł), inaczej `invalid_response`; `AiConnectionException::$diagnostics` (kod zakończenia, tokeny wyjścia/rozumowania) tylko do logów i Langfuse | `AiConnectionException`, `EmptyReply`, `chat-api.js` |

## 5. Decyzje i pułapki

| Temat | Przyjęte rozwiązanie | Dlaczego / czego nie robić |
|---|---|---|
| Konfiguracja | jawne ustawienia w `config/app.php`, sekrety tylko ze środowiska procesu (`src/settings.php`) | nie przenosić kluczy do `config/app.php`; zmiana Compose/FPM wymaga odtworzenia kontenerów przez operatora |
| Nazwy kluczy | `OPEN_AI_KEY`, `GEMINI_KEY`, `ANTHROPIC_API_KEY`, `ZAI_API_KEY`, `OVH_AI_ENDPOINTS_ACCESS_TOKEN`, `OPENROUTER_API_KEY` | nazwy wybrane przez właściciela; nie „poprawiać” na `OPENAI_API_KEY` itp. |
| Sieć MCP | aplikacja w sieciach `default` i zewnętrznej `ai`; `MCP_SEARCH_URL` (domyślnie `http://mcp-search:8000/mcp`), opcjonalnie `MCP_AUTH_TOKEN` (Bearer) | brak sieci `ai` = `search.status: unavailable` (DNS); brak/zły token = `unauthorized`; PHP na hoście potrzebuje `http://127.0.0.1:8890/mcp` |
| Podgląd UI | otwierać `http://localhost:8181/chat` | `file:///…/chat.html` nie działa (brak API); po zmianie JS podbić `?v=` w importach, bo przeglądarka trzyma cache modułów |
| Reverse proxy | limit logowań liczy `REMOTE_ADDR`, a dla zaufanych peerów z `TRUSTED_PROXIES` adres klienta z `X-Forwarded-For` od prawej | bez `TRUSTED_PROXIES` nagłówek `X-Forwarded-For` jest ignorowany; ustaw adresy/CIDR zaufanego reverse proxy w środowisku |
| Szyfrowanie | szyfrowane są wybrane pola, nie cały plik SQLite | metadane (czasy, ID, liczba wiadomości) pozostają jawne; dostawca AI widzi treść rozmowy |
| Git | gałęzie z `develop`, push tylko `develop`, `master` tylko przez PR | patrz `GIT-FLOW.md`; nie scalać lokalnie do `master` |
| Testy UI | `composer test-ui` (`bin/test-ui.sh`: `node --test` bez izolacji procesów) | w ograniczonym środowisku agenta izolacja procesów zawodzi; skrypt wybiera `--test-isolation=none` (Node ≥ 23.6, CI: 24) albo `--experimental-test-isolation=none` (Node 22) |
| Uprawnienia plików | ACL repo ma `other::---`; nginx (uid 101 w kontenerze) ma osobny wpis: `u:101:x` na katalogu repo i `u:101:rX` (także domyślny) na `public/` | bez tego CSS/JS trafiają do PHP (404/503) i czat nie działa, choć `/chat` zwraca 200; nie nadawać `o+r` — `.env` musi mieć `660` |

## 6. Stałe operacyjne

- **Porty:** aplikacja `8181` (Nginx), MCP w sieci Docker `mcp-search:8000`, E2E `18181/18182`, poczta E2E `mail-trap.dom`.
- **Limity / timeouty:**
  - logowanie: 5 nieudanych prób / 900 s osobno dla IP i e-maila (`LoginAttemptLimiter`); hasło min. 10 znaków;
  - obraz wejściowy: max 512 KiB po stronie serwera (`ChatImageValidator::MAX_BYTES`), przeglądarka skaluje do 1600 px; obraz generowany Gemini: max 8 MiB;
  - MCP: odpowiedź max 1 MiB, timeout 45 s; wspierane wersje protokołu w `McpSearchClient::SUPPORTED_PROTOCOLS`;
  - filtry wyszukiwania: token 1–64 znaki, maks. 10 `must_have` + 10 `exclude` (przed deduplikacją), fraza ≤ 100 znaków, maks. 5 domen, złożone zapytanie ≤ 1000 B (`SearchQuery`);
  - fetch: 1 MiB / 16 000 znaków na stronę; badanie: 20 źródeł, 100 000 znaków kontekstu, 80 zapamiętanych wykluczeń;
  - kompakt historii: `context_recent_turns` = 8 pełnych tur (config/DI), starsze wiadomości użytkownika cięte do 300 znaków (`HistoryCompactor`);
  - AI: OVH `ovh_ai.timeout` 300 s (`config/app.php`), katalog modeli 30 s; `ProviderTransport` ponawia chwilowe HTTP `502`/`503`.
  - Agent (`/agents` i CLI): `max_iterations` = 6, `research_max_iterations` = 8 (maks. 7 dodatkowych operacji WWW + tura syntezy po 1. zatwierdzonym wyszukaniu w `/agents`), `daily_token_budget` = 200 000 (+ doładowanie `+50 000` per użytkownik przez `/api/agent/budget/add`), `daily_write_limit` = 15, `approval_timeout_seconds` = 600 (`config/app.php`).
  - PHP-FPM: `php_admin_flag[display_errors] = off` i `log_errors = on` w `docker/php-fpm-env.conf`, aby ostrzeżenia PHP nie psuły odpowiedzi JSON.
- **Dane runtime:** `var/database/app.sqlite`, `var/logs/` — poza Git, przetrwają restart kontenera (bind mount katalogu repo).
- **Języki:** rozmowa/dokumentacja projektowa po polsku; nazwy w kodzie po angielsku; komunikaty UI obecnie po polsku bezpośrednio w JS/HTML (brak warstwy i18n).
- **Zależności infrastrukturalne:** Docker + Compose, zewnętrzna sieć Docker `ai` z kontenerem `mcp-search`, SMTP z `MAIL_DSN` (w dev zewnętrzny `mail-trap.dom`), dostęp HTTPS do API dostawców AI.

## Aktualizacja

- **Redesign UI (styl Landing Page):** `public/ui/virral-tokens.css` jest źródłem prawdy dla kolorów, odstępów, kresek i fontów (`--bg-chat` `#fdfcfb`, `--bg-agents` `#f9efec`, `--bg-lore` `#f5ecdf`, ciemny motyw `body[data-theme="dark"]`). Aktywny tryb (`data-mode="chat|agents|lore"`) zaznaczany jest wyłącznie podkreśleniem. Pasek zasobów i tarcza `taint` w `/agents` są zwinięte pod ikonami z boku nagłówka; pomoc Markdown dostępna jest pod ikoną `h` w kółku przy polu wpisu.
- **Budżet tokenów `AgentRunner`:** limit dzienny sprawdzany jest wyłącznie przed startem nowego przebiegu (wymagana rezerwa min. `10 000` tokenów lub 10% budżetu); przekroczenie limitu w trakcie już rozpoczętego przebiegu nigdy nie wyrzuca zebranej pracy, tylko wymusza natychmiastową turę syntezy końcowej bez dalszych narzędzi.

### Moi Agenci (`/agents`), rejestr narzędzi i pętla `AgentRunner`

- Zakładka `/agents` (`public/ui/agents.html`) jest odizolowana od `/chat` i ogranicza wybór dostawców do listy `agent.allowed_providers` (`anthropic`, `google`, `openai`). Zawiera pasek zasobów (`/api/agent/resources`: zużycie tokenów z dziennego budżetu 200 000, przycisk `+50 000` na `/api/agent/budget/add`, limit akcji `Write` 15/dobę, szacowany dzienny koszt USD), zwijane chipy uprawnień (`ResizeObserver`), edytowalne zapisane prompty oraz szyfrowany *Dziennik akcji* (`/api/agent/audit`).
- `ToolRegistry` rejestruje wyłącznie skonfigurowane narzędzia (`WebSearchTool`, `WebFetchTool`, `TodoistFindTasksTool`, `TodoistAddTaskTool`, `HomeAssistantGetStateTool`, `HomeAssistantCallServiceTool`, `CalendarListEventsTool`, `MailListRecentTool`, `MailReadTool`, `AgentMemorySaveTool`). Każde narzędzie ma poziom `ToolRisk` (`Read`, `ExternalRead`, `Write`, `Destructive`), deterministyczną walidację argumentów w `ToolSchemaValidator` (podzbiór JSON Schema z `additionalProperties=false`) i flagę `producesUntrustedData()`.
- `AgentToolClientInterface::generateWithToolCalls()` ujednolica wywołania narzędzi (neutralne DTO `ToolCall`/`ToolResult` z zachowaniem `usage`, w Gemini także `thoughtSignature`, `functionCall.id` i `toolConfig: NONE` w turze syntezy).
- `AgentRunner` wykonuje pętlę do `max_iterations = 6`: akcje `Read` uruchamia automatycznie z wpisem w szyfrowanym `AgentAuditRepository`, a akcje `Write`/`Destructive` zatrzymuje przez `ApprovalPolicy` w `AgentApprovalRepository` (bez blokowania PHP-FPM) i zwraca kartę `Allow`/`Deny` (`/api/agent/approvals/{id}/decision`). W trybie agenta z domyślnie włączonym `AI może prosić o WWW (ASK)` (`public/ui/agents.html`, `#research-mode` domyślnie `checked`) i bez gotowych źródeł `ChatService` wywołuje `AgentRunner` z `allowWebAsk: true` — model widzi jednocześnie narzędzia agenta oraz `web_search`/`web_fetch` (`ExternalRead`), a prośba o WWW trafia do `ResearchService::propose(..., 'ai')` jako karta zgody `Allow`/`Deny` w panelu źródeł (bez wykonywania ruchu sieciowego). Po pierwszym zatwierdzonym wyszukaniu (gdy istnieją już źródła/decyzje WWW) `ResearchReplyGenerator` w trybie `/agents` uruchamia `AgentRunner::runResearchLoop()` — odizolowaną, skażoną (`tainted = true`, zero narzędzi `Write`/`Destructive`) pętlę do `research_max_iterations = 8` (maks. 7 dodatkowych wywołań `web_search`/`web_fetch` + tura syntezy), aby agent mógł samodzielnie dociągnąć pełne artykuły i fakty do tematu.

### CLI pod cron i Telegram (`bin/agent-run.php`)

- `AgentCliRunner` uruchamia nazwane zadania z `config/app.php` (`agent.tasks`, np. `daily_brief`) z blokadą wyłączności `flock` (`var/cache/agent-run.lock`), żeby kolejne wywołania crona nie nakładały się podczas oczekiwania na decyzję.
- `TelegramApprovalGateway` (`TELEGRAM_BOT_TOKEN`, `TELEGRAM_CHAT_ID`) obsługuje zgody `Allow`/`Deny` przez wychodzący HTTPS `getUpdates` (`long-polling`, bez otwierania portów), weryfikuje stałe `chat_id` właściciela i traktuje brak decyzji po `approval_timeout_seconds` (600 s) jako `Deny`.

### Home Assistant, Kalendarz iCal, Gmail (Read), pamięć i `taint tracking`

- **Home Assistant:** `ha_get_state` (`Read`) i `ha_call_service` (`Write`) korzystają z osobnych białych list z `config/app.php` i zmiennych `HA_READ_ENTITIES`, `HA_WRITE_SERVICES`, `HA_WRITE_ENTITIES`. Kod PHP twardo blokuje domeny krytyczne (`lock.*`, `alarm_control_panel.*`, `shell_command.*`, bramy `cover.*`), waliduje zakresy parametrów światła (`white`, `color_temp_kelvin`), blokuje mutacje scen i pokazuje efekt sceny na karcie `Allow`.
- **Kalendarz iCal i poczta Gmail:** `calendar_list_events` (`CALENDAR_ICS_URLS`) obsługuje walidację iCal i rozwijanie reguł `RRULE`. `mail_list_recent` i `mail_read` (`GMAIL_IMAP_*`, z normalizacją spacji w haśle aplikacji) działają wyłącznie w trybie odczytu (wysyłka wyłączona), a `MailPriorityClassifier` programowo klasyfikuje priorytety `P1–P4` na podstawie domen, kontaktów i etykiet `X-GM-LABELS`.
- **Taint tracking:** po pierwszym odczycie danych oznaczonych `producesUntrustedData() = true` (m.in. poczta, WWW) `AgentRunner` fizycznie usuwa z listy narzędzi modelu wszystkie akcje `Write` i `Destructive`, a UI wyświetla tarczę trybu tylko do odczytu.
- **Pamięć długoterminowa:** `AgentMemoryRepository` przechowuje szyfrowane wpisy pamięci (`/api/agent/memory`), a zapis z poziomu modelu (`AgentMemorySaveTool`) wymaga jawnej zgody `Allow`/`Deny`.

### Wielozapytaniowe wyszukiwanie WWW (multi-query)

- Panel wyszukiwania obsługuje wiele zapytań naraz, akcję `approve-all` (zbiorcze zatwierdzenie oczekujących zapytań) oraz automatyczne wczytywanie zapytań z pola promptu. Checkbox list doraźnych nosi etykietę `Jednorazowe`, a błędy walidacji z backendu wyświetlają w UI konkretny szczegół przyczyny.

### MCP Search w czacie

- `ChatService` deleguje odpowiedź do `ChatReplyGeneratorInterface`. Implementacja
  `ChatReplyGenerator` wykonuje zatwierdzone wyszukanie, przekazuje niezaufane wyniki
  do wybranego klienta AI i dopisuje URL źródeł do szyfrowanego tekstu odpowiedzi.
- `McpSearchClient` obsługuje Streamable HTTP (JSON/SSE), inicjalizację, negocjację
  protokołu, sesję, `tools/list`, `tools/call` i zamknięcie sesji; limit odpowiedzi 1 MiB,
  timeout wywołania/odczytu 45 s. Nie otrzymuje kluczy dostawców AI.
- Domyślny tryb WWW to ASK. Zgoda dotyczy jednego jawnego zapytania i nie przechodzi
  na kolejną wiadomość. Wyszukiwanie jest oddzielne od wiadomości; checkboxy zbierają źródła. Fetch wymaga jawnej zgody: „Kontynuuj z wybranymi stronami” zatwierdza pobranie zaznaczonej listy bez dodatkowych pytań; ręczne akcje zachowują Allow/Deny.
- `MCP_SEARCH_URL`: aplikacja/Compose/FPM domyślnie używają `http://mcp-search:8000/mcp` (przekazywany z pliku środowiska). `MCP_AUTH_TOKEN` przekazuje opcjonalny token Bearer do serwera MCP (np. `https://szukaj.dom/mcp`; zdalne endpointy z tokenem wymagają TLS, a status 401/403 jest mapowany na `unauthorized`).
  PHP uruchomione na hoście wymaga jawnego `http://127.0.0.1:8890/mcp`.
  Samodzielny skrypt diagnostyczny nadal domyślnie używa adresu hosta.
  Wymagana wspólna sieć Docker `ai`; działające kontenery trzeba do niej podłączyć.
- Chroniony `GET /api/search/status` sprawdza tylko inicjalizację i narzędzie, bez WWW.
  `search.status: unavailable` zawiera bezpieczne kody `reason`/`stage`; te same kody
  są logowane bez zapytań, historii, sesji i surowych wyjątków.
- `bin/check-mcp-search.php` sprawdza protokół bez wczytywania konfiguracji,
  sekretów i bazy. Wyszukanie wymaga jawnego `--query` i `--approve-search`.
- Szczegóły: `docs/MCP-USAGE.md`. Testy: `McpSearchClientTest`, `ChatSearchTest`,
  `ProviderRoutingTest` i `tests/ui/chat-search.test.mjs`.

Aktualizuj `REPO.md` w tym samym commicie, gdy zmienia się architektura, uruchamianie, trwały mechanizm, limit, struktura katalogów albo znana pułapka. Nie wpisuj statusu zadania, doraźnych obejść ani sekretów.

### Badanie wybranych źródeł

- `ResearchService` zarządza wyborem i jednorazowymi decyzjami, a `ResearchReplyGenerator` przekazuje wyłącznie treść pobranych, zaznaczonych źródeł. Kontroler tylko mapuje wejście.
- `ResearchRepositoryInterface` i szyfrowana tabela `research_workspaces` przechowują wyniki, koszyk oraz decyzje per użytkownik/rozmowa; scope 0 jest szkicem przenoszonym przy utworzeniu czatu.
- `PublicWebPageFetcher` sprawdza publiczny IPv4 i przypina połączenie do niego; obsługuje HTML/tekst bez cookies i JS. Śledzi maks. 3 przekierowania (także na inny host): każdy hop przechodzi `PublicWebUrl::normalize`, świeże DNS i kontrolę publicznego IPv4; https→http (`insecure_redirect`), pętla (`redirect_loop`), czwarty hop (`too_many_redirects`) i brak/zły `Location` (`redirect`) kończą fetch. Jeden limit 15 s na cały łańcuch. Ekstrakcja treści z `main`/`article`/`[role="main"]` (E3.1), usuwanie boilerplate'u i banerów zgód, cięcie 16 tys. znaków na granicy akapitu; limit 1 MiB / 16 tys. znaków na stronę; 20 źródeł / 100 tys. znaków kontekstu.
- `WebToolClientInterface` daje natywne prośby AI o search/fetch; wywołanie tworzy oczekującą decyzję, nigdy zgodę. Modele generujące obrazy Gemini nie otrzymują tools.
- `chat-research.js` obsługuje pojedyncze wyszukiwanie na jedną wymianę zdań (nowe wyszukiwanie zapisuje wyniki do czystego stanu, a wygenerowanie odpowiedzi automatycznie czyści stan badania); checkbox nie oznacza zgody na fetch. Szczegóły API i testów w `docs/MCP-USAGE.md`.

### Licencja i walidacja Composer

Projekt jest na licencji MIT (LICENSE). Przed commitem używaj `composer validate --strict --no-check-publish`, zgodnie z GitHub Actions; walidacja bez --strict przepuszcza ostrzeżenia, które blokują CI.

### Ochrona przed zgadywaniem haseł

- `LoginAttemptLimiterInterface` jest wymaganą zależnością `AuthService`; implementacja używa `LoginAttemptRepositoryInterface` i wspólnej tabeli `login_attempts` w SQLite.
- Limit 5 nieudanych prób w ruchomym oknie 900 s, osobno dla e-maila i IP. Rezerwacja w transakcji `BEGIN IMMEDIATE` poprzedza sprawdzenie hasła; udana próba zwalnia tylko własny wpis. Zablokowane próby nie przedłużają okna. HTTP 429 zawiera `Retry-After` i `Cache-Control: no-store`.
- Identyfikatory to HMAC z klucza indeksowania danych użytkownika i osobnymi prefiksami; nie zapisujemy jawnych adresów ani haseł. E-mail limitera jest przycinany i sprowadzany do małych liter; nie zmienia to reguł wyszukiwania kont. IP jest normalizowany binarnie (w tym IPv6).
- Kontroler rozwiązuje adres klienta z `REMOTE_ADDR`, a gdy peer należy do `TRUSTED_PROXIES` (adresy/CIDR, domyślnie pusto) — z `X-Forwarded-For` od prawej (pierwszy adres spoza zaufanych proxy). Bez `TRUSTED_PROXIES` nagłówki klienta są ignorowane. Brak poprawnego IP trafia do wspólnego koszyka.
- Przeterminowane wpisy są usuwane przy rezerwacji kolejnej próby; bez kolejnych logowań mogą pozostać w bazie. Rejestracja wymaga 10 znaków Unicode; starsze hasła nadal pozwalają się logować.

### Obowiązkowe potwierdzanie e-maila

- `AuthService` sprawdza `email_confirmed_at` po poprawnej weryfikacji hasła i przy walidacji istniejącej sesji. Wymóg dotyczy wszystkich kont, także wcześniej zarejestrowanych; nie ma automatycznej migracji potwierdzeń.
- `EmailConfirmationRequiredException` jest mapowany na HTTP 403, kod `email_confirmation_required` i no-store. Nie powstaje nowa sesja ani cookie; błędne dane logowania nadal zwracają 401. Wylogowanie działa również dla starej sesji niepotwierdzonego konta.
- Istniejący endpoint `/api/auth/verify-email` zatwierdza konto i unieważnia link przez usunięcie jego hasha. Błędny albo wykorzystany link zwraca 422.
- Awaria SMTP nie usuwa utworzonego konta i nie omija wymogu potwierdzenia. Nie ma endpointu ponownej wysyłki; obsługa niedostarczonego lub utraconego linku wymaga osobnego zadania. Testy używają wyłącznie poczty atrapowej.

### Reset zapomnianego hasła

- `POST /api/auth/forgot-password` → `AuthService::forgotPassword()`: najpierw `PasswordResetLimiter` (3 prośby / 900 s osobno na e-mail i IP; ta sama tabela `login_attempts`, ale prefiksy HMAC `reset-limit/…`, więc nie zużywa limitu logowania i odwrotnie; prośba nie jest zwalniana). Dopiero potem wyszukanie konta. Odpowiedź jest identyczna dla istniejącego i nieistniejącego konta, a wynik wysyłki trafia wyłącznie do logu (nie zwracać pola `sent` — ujawnia istnienie konta).
- Token: 32 losowe bajty hex w linku `/?reset_token=…`, w bazie tylko sha256 w `users.password_reset_token` + `password_reset_expires_at` (+1 h). Nowa prośba nadpisuje poprzedni token.
- `POST /api/auth/reset-password` → `UserRepository::resetPasswordWithToken()`: jeden `UPDATE … WHERE id AND token AND expires_at > now` w transakcji; `rowCount() !== 1` = link już zużyty (wyścig dwóch żądań) → 422. Ten sam UPDATE czyści token, potwierdza niepotwierdzony e-mail (decyzja właściciela: link dowodzi dostępu do skrzynki) i usuwa wszystkie sesje użytkownika.
- `landing.html` po odczytaniu tokenu usuwa go z paska adresu (`history.replaceState`). 429 pokazuje czas oczekiwania z `Retry-After`.
- `LoginRateLimitException` przyjmuje opcjonalny komunikat; middleware mapuje oba limity na 429 + `Retry-After`.

### Z.ai / GLM (2026-11-23)

- `ZaiEndpointPolicy` dopuszcza na allowliście oba oficjalne endpointy Z.ai: domyślny `https://api.z.ai/api/paas/v4/` oraz Coding Plan `https://api.z.ai/api/coding/paas/v4/` (normalizuje brak `/` i ewentualny sufiks `/chat/completions`, blokuje obce domeny). Env: `ZAI_API_KEY` + opcjonalny `ZAI_BASE_ENDPOINT` (przekazywany przez `docker-compose.yml` → `docker/php-fpm-env.conf` → `src/settings.php`).
- `OpenAiCompatClient` implementuje `MultimodalClientInterface` (`generateReply()` z `usage`), wymusza minimum `max_tokens >= 8192` (`MIN_MAX_TOKENS`) i ponawia chwilowy HTTP `429` do 2 razy z backoffem (`Retry-After` max 5 s; kod konta/salda `1113` przerywa natychmiast bez retry).
- `ZaiModelCatalogue` cache'uje listę modeli z `docs.z.ai/openapi.json` w pamięci i w `var/cache/zai-models.json` (TTL 1 h, fallback do starego cache przy awarii sieci).

### DeepSeek (dostawca czatu, 2026-11-08)

- `DeepSeekProvider` na wspólnym `ProviderTransport` (OpenAI-compatible, `Bearer`): `POST /chat/completions`, `max_tokens` 8192; narzędzia `web_search`/`web_fetch` w trybie ASK dla obu modeli. Selektor: `deepseek:<model>`.
- Katalog jest **stały** (`deepseek-flash`, `deepseek-v4-pro`, tekst, bez obrazów) — DeepSeek nie wystawia metadanych możliwości, `listModels()` nie robi zapytania sieciowego (odmiennie niż OpenRouter).
- Env: `DEEPSEEK_API_KEY` + opcjonalny `DEEPSEEK_BASE_URL` (domyślnie `https://api.deepseek.com`; `src/settings.php` normalizuje ukośnik końcowy, bo Guzzle rozwiązuje `base_uri` względnie). `DEEPSEEK_BASE_URL_ANTHROPIC` to niespaiwana notatka właściciela.
- Pusta treść odpowiedzi bez wywołania narzędzia → `invalid_response` jak u pozostałych dostawców OpenAI-compatible tej linii. W trybie badania `content: null` z `tool_calls` to poprawne żądanie zgody, nie błąd — zwraca `webRequest`.

### Role i zarządzanie dostawcami AI (2026-11-09)

- **Role:** `users.role` (`admin`/`user`, domyślnie `user`). Pierwszy użytkownik = `admin` (w `UserRepository::createUser`), kolejni zawsze `user`; migracja jednorazowo awansuje najwcześniejsze konto. `AuthMiddleware` dokłada `role` do requestu; `AdminOnlyMiddleware` zwraca **404** nie-adminowi (endpointy admin niewidoczne). Endpointy admin: `GET/POST/PUT/DELETE /api/ai-providers`, `POST/DELETE /api/ai-models` — po `AuthMiddleware`, potem `AdminOnlyMiddleware`.
- **Sekret dostawcy:** nigdy w odpowiedzi API (tylko `has_secret: bool`); plaintext szyfrowany w bazie przez `SecretService` (sodium, `DB_HASH`), odszyfrowywany wyłącznie w `AiClientFactory`.
- **Pułapka (ważna):** `DI\Bridge\Slim\ControllerInvoker` **nie rzutuje** stringowych argumentów trasy `{id}` na typ int; parametr kontrolera `int $id` przy `declare(strict_types=1)` rzuca `TypeError`. Poprawny wzór: `(int)$request->getAttribute('id')` (tak robi `AiAdminController`). `TaskController::update/delete` nadal ma `int $id` — latentny bug, do naprawy.

### Ślady Langfuse (obserwowalność czatu)

- `ChatService` (ścieżki wiadomości i kontynuacji badania) woła `LangfuseTrace::span()` — **jeden płaski span `chat-turn-<n>` na udaną turę** przez OTLP/HTTP JSON (`/api/public/otel/v1/traces`, Basic auth, `x-langfuse-ingestion-version: 4`). Atrybuty: `service.name`, `session.id` (ID rozmowy), `gen_ai.request.model`, `gen_ai.usage.input/output_tokens`, `chat.turn`, `chat.history_messages`, `chat.history_chars` + `chat.*` z `$extra`. Treść promptów i odpowiedzi nigdy nie jest wysyłana.
- Wysyłka jest **synchroniczna w obrębie żądania** (timeout 3 s, connect 2 s) — wolny Langfuse może opóźnić odpowiedź czatu. Błędy to wyłącznie warning w logu (`Langfuse HTTP <kod>` / `Langfuse error`) — nigdy nie przerywają czatu; wyjątek w trakcie tury nie zostawia śladu ani tokenów.
- **Pułapka:** bez `LANGFUSE_ENABLED=true` wysyłka jest wyłączona — Compose domyślnie przekazuje `false`, a zmienna z kontenera ma pierwszeństwo przed `.env` (Dotenv immutable), więc po zmianie `.env` trzeba odtworzyć kontener. Adres: `LANGFUSE_BASE_URL`, domyślnie `https://cloud.langfuse.com`.
- Weryfikacja: brak błędu w logu aplikacji + span `chat-turn-*` w panelu Langfuse (filtr po `session.id`). Skrypt `bin/check-langfuse.php` istnieje tylko w drugiej, lokalnej linii kodu — nie jest częścią tej gałęzi.
- Każdy klient AI ma `generateReply()` zwracające `AiReply` z `usage` (`MultimodalClientInterface`); `ChatReplyGenerator::reply()` używa go dla odpowiedzi bez narzędzi (np. po zebraniu źródeł). Wcześniej ta ścieżka wołała `generate()` i gubiła tokeny.
- Skill agenta `langfuse` (github.com/langfuse/skills) bywa zainstalowany lokalnie w `.claude/skills/` — nie jest częścią repo.

### Panel testowy wyłącznie w development

- `src/routes.php` rejestruje `/test-api` wyłącznie, gdy `settings.environment` jest dokładnie `dev`; domyślnie `prod` (404).
- `APP_ENV` nadpisuje jawne ustawienie `config/app.php`; Compose i PHP-FPM przekazują tę nazwę środowiska. Zmiany wymagają odtworzenia kontenerów przez operatora.
- Szablon panelu jest w `resources/views/test-api.html`, poza document root; dawny `/ui/index.html` nie stanowi obejścia warunku trasy. Nie przenosić szablonu z powrotem do `public`.

### Lokalna poczta developerska

- Projekt nie uruchamia własnej skrzynki (Mailpit i `docker-compose.dev.yml` usunięte 2026-10-20). Dev i prod wysyłają przez `MAIL_DSN` ze środowiska, bez nadpisań w Compose; pocztę testową odbiera zewnętrzny `mail-trap.dom` poza repo.
- Potwierdzanie kont testowych: link z wiadomości w `mail-trap.dom` do `app_url` (lokalnie localhost:8181). Nie ma obejścia potwierdzania ani zmian rzeczywistych kont; szczegóły w `docs/KONFIGURACJA.md`.

### Start dev/prod

- `dev-start.sh [--dry-run]` (zawsze dev) i `prod-start.sh [--dry-run]` (zawsze prod, wywołuje `dev-start.sh prod`) eksportują tryb jako `APP_ENV` i wywołuje `sudo --preserve-env=APP_ENV docker compose` (prod dodaje `docker-compose.prod.yml`). APP_ENV powłoki nie wpływa na wybór trybu. Skrypt nie analizuje plików środowiska.
- `docker-compose.prod.yml` wymusza APP_ENV=prod w app. Poczta w obu trybach z `MAIL_DSN`.
- Start app poprzedza start Nginxa bez odtwarzania; reload Nginxa odświeża upstream po zmianie adresu app. Błąd startu app przerywa skrypt przed operacjami na Nginxie. Dry-run tylko pokazuje komendy.

### Jawna kontynuacja badania i listy wyszukiwań

- Każde udane wyszukiwanie tworzy osobną listę w `research_workspaces` (`state['lists']`, tryb `pool` lub `ephemeral` + `saved: bool`) i automatycznie zaznacza jej wyniki (do limitu 20 źródeł), **bez kasowania wcześniejszych list i pobranych stron (`pages` cache)**. Po odpowiedzi AI `ResearchReplyGenerator` wywołuje `ResearchService::clearEphemeral()` — usuwa wyłącznie listy doraźne (`ephemeral` bez `saved`), natomiast zaznaczone listy trwałe zostają w sesji na kolejne pytania. „Usuń wszystkie” (`DELETE /api/research`) czyści wszystkie listy, wyniki i źródła.
- `PUT /api/research/sources` obsługuje zarówno pojedyncze źródło (`{ id, selected }`), jak i operacje na liście: checkbox całej listy (`{ list_id, selected }`), utrwalenie (`{ list_id, saved: true }`) oraz usunięcie koszem (`{ list_id, delete: true }`). Gdy nic nie jest zaznaczone (`sources` puste), żaden wynik WWW nie trafia do promptu.
- Decyzja Allow dla wyszukania WWW (także zaproponowanego przez AI) zostawia wyniki do wyboru i pobrania przyciskiem „Kontynuuj” (lub automatycznie przy wysłaniu promptu z pola wiadomości); decyzja Deny lub pojedynczy fetch oraz przycisk „Kontynuuj” w modalu (po pobraniu zaznaczonych stron) kontynuują odpowiedź na ostatnie pytanie użytkownika przez `POST /api/chats/{id}/messages/{messageId}/continue` — bez dopisywania sztucznej wiadomości użytkownika.
- **Smart UX czatu i przycisk `+`:** dolny pasek wyszukiwania (`#search-panel`) oraz wszystkie filtry (`Bez`, `Musi zawierać`, `Dokładna fraza`, `Strona` w `#search-more-panel`) są domyślnie zwinięte; na ekranie zostaje czyste pole promptu z małym przyciskiem `+` (obrazy PNG/JPEG/WebP dla modeli z vision oraz pliki tekstowe do 12 KB tekstu dla każdego modelu) i dwa małe przyciski (`WWW / Szukaj`, `Źródła (N)`). Przy wysyłaniu wiadomości i po odpowiedzi AI cały UX wyszukiwania chowa się automatycznie bez kasowania wpisanego promptu.
- `chat_messages.kind` (`message` / `approval_request` / `continuation`): prośby AI o zgodę zapisują się jako `approval_request` i renderują jako osobne chipy; mechaniczne wiadomości asystenta są pomijane w `historyForModel`, natomiast instrukcje użytkownika zawsze trafiają do kontekstu.
- Własny draft w polu czatu zostaje zachowany. Zmiana rozmowy i niepewna odpowiedź API zatrzymują operację. Błąd pojedynczej strony pozwala użyć pozostałych treści. Blokady sesji, modelu i powtórnego wysłania pozostają aktywne.

- Stan `researchContinuation` blokuje edycję/wysyłkę i wybór modelu przez cały ciąg fetch → żądanie AI. ResearchPanel pokazuje odpowiedni etap na przycisku i zachowuje disabled/aria-busy po renderowaniu. Blokada kończy się po zakończeniu operacji (również błędem); nie oznacza potwierdzenia odpowiedzi dostawcy.

### Modal wyników i magazyn źródeł

- `chat-research-modal.js` zarządza natywnym dialogiem umieszczonym poza `#app`, przywołaniem z bocznej listy i dolnego paska, lekkim rozmiarem dopasowanym do treści (`data-mode="approval"` dla małej karty zgody Allow/Deny, `data-mode="results"` dla widoku list) oraz przywracaniem fokusu. `chat-research.js` renderuje listy wyszukiwań (z checkboxem listy, przyciskiem „Zapisz / Utrwal” i koszem „Usuń”) i 3 akcje w stopce dialogu: `Kontynuuj`, `Nowy prompt` (zamyka okno, zostawia wybrane źródła i fokusuje pole promptu) oraz `Nowa sesja` (`POST /api/research/new-chat` — kopiuje wybrane źródła i pobrane strony do szkicu `chat_id=0` nowej rozmowy).
- Zamknięcie modalu przed wysłaniem odpowiedzi nie czyści magazynu. Listy wyszukiwań, wybrane źródła i pobrane teksty są w szyfrowanym `research_workspaces`, nie w jawnym localStorage. Po wygenerowaniu odpowiedzi czyszczone są wyłącznie listy doraźne (`clearEphemeral`); listy trwałe zostają w sesji do ręcznego odznaczenia, usunięcia koszem lub „Usuń wszystkie”.
- Kliknięcie „Kontynuuj” zamyka dialog na czas fetch i AI. Kontekst backendu zawiera tytuły, adresy, statusy, snippet z wyszukiwarki (≤ 400 znaków, także przy `failed`/`denied`), kod przyczyny przy `failed`, teksty i informację o skróceniu; teksty już pobrane są używane ponownie z cache `pages`. Obowiązują dotychczasowe limity 20 źródeł / 100 tys. znaków.


### Audyt: autoryzacja, katalog i start bazy

- `AuthMiddleware` z `SessionAuthenticatorInterface` waliduje sesję raz dla grupy prywatnych tras i ustawia `userId`. `SessionTokenResolver` zachowuje pierwszeństwo Bearer przed cookie; wylogowanie unieważnia obie przedstawione sesje. Katalog modeli/połączeń pozostaje publiczny.
- `ModelCatalogInterface` / `ModelCatalogService` przechowują prezentację i możliwości modeli, niezależnie od zapisu rozmów. `ModelSelector` rozdziela dostawcę i identyfikator, zachowując obsługę dawnych modeli OVH.
- `bin/migrate.php` uruchamia schemat i inicjalizację ochrony wyłącznie pustej bazy. Compose uruchamia go przez `docker/start-app.sh` przed FPM; błąd blokuje start. Istniejące jawne dane nadal wymagają oddzielnej, świadomej procedury ochrony danych. HTTP tylko sprawdza gotowość, bez migracji. Uruchomienia poza Compose wymagają wcześniejszego lokalnego wykonania migratora przez operatora.
- Puste wyniki MCP wymagają jawnego `status: empty`, `source: null`, `results: []` i braku błędów. Nieznane wersje protokołu są odrzucane; lista i testy są w `McpSearchClient::SUPPORTED_PROTOCOLS` i `McpSearchClientTest`.
