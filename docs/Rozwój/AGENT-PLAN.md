# AGENT-PLAN: od czatu do agenta z narzędziami

Status: zatwierdzony przez właściciela (2026-12-05). Dokument nie zmienia kodu `../../src`.
Stan wyjściowy: gałąź `feat/agent-tools-plan` (od `develop` @ 278fcfb), README v1.0.0, STATUS z 2026-11-22.

## 1. Cel

Rozbudować Virral Agents z prywatnego czatu AI do agenta, który może korzystać z narzędzi
(Todoist, Home Assistant, kalendarz, GitHub, odczyt poczty) na serwerze Optiplex, także bez otwartej
przeglądarki (cron), przy zachowaniu zasad bezpieczeństwa projektu: zgoda użytkownika na
każdą ryzykowną akcję, szyfrowanie danych, brak sekretów w repozytorium i w kontekście modelu.

## 2. Co już jest (do wykorzystania)

- `ChatProviderInterface`, `ProviderRegistry` i 7 klientów: Anthropic, Gemini, OpenAI (Responses API), OpenRouter, DeepSeek, Z.ai (`OpenAiCompatClient`, osobny rejestr modeli), OVH (`OvhAiClient`).
- `WebToolClientInterface::generateWebReply()` jest już zaimplementowane we **wszystkich 7 klientach**, ale ma na sztywno zaszyte `WebTools` i zwraca web-specyficzne `AiReply::$webRequest`.
- `ToolCallingClientInterface::generateWithTools()` istnieje dziś wyłącznie w `OpenAiCompatClient` i zwraca surową tablicę OpenAI (bez `usage` i bez jednolitego DTO).
- `WebTools` (`web_search`, `web_fetch`) z ostrą walidacją argumentów (`WebTools::request()` odrzuca nieznane klucze).
- Przepływ ASK: `/research/actions`, `/research/decisions` (Allow/Deny) — model tylko proponuje, wykonanie po zgodzie.
- Wyniki z WWW oznaczone w prompcie jako niezaufane dane, nie instrukcje (`ChatReplyGenerator`).
- Szyfrowanie pól (XChaCha20-Poly1305), `SecretService`, Langfuse (ślad tury bez treści), `HistoryCompactor`.

## 3. Czego brakuje

1. Ogólny rejestr narzędzi (dziś `WebTools` jest na sztywno) i własny walidator podzbioru JSON Schema (bez nowych zależności).
2. Wznawialna pętla agenta (maszyna stanów w SQLite) z limitem iteracji, budżetem tokenów i technicznym śledzeniem skażenia kontekstu (taint tracking).
3. Poziomy ryzyka narzędzi i polityka zgód (z zachowaniem ASK dla WWW).
4. Kanał zgód poza przeglądarką (Telegram long-polling po HTTPS, zero otwartych portów) oraz uruchamianie z crona.
5. Jednolity, neutralny kontrakt tool callingu (`ToolCall` / `ToolResult` DTO + `usage`) tłumaczony osobno w każdym dostawcy (dziś każdy dostawca umie już `generateWebReply`, ale brakuje ogólnego przekazywania listy narzędzi i historii `tool_result`).
6. Narzędzia do usług zewnętrznych.
7. Dziennik audytu wykonanych akcji (szyfrowany) i trwałe liczniki limitów dobowych.

## 4. Proponowana architektura

### 4.1 Interfejs narzędzia (szkic)

```php
interface AgentToolInterface
{
    public function name(): string;
    public function description(): string;
    /** JSON Schema parametrów, additionalProperties=false */
    public function schema(): array;
    public function risk(): ToolRisk;           // Read | ExternalRead | Write | Destructive
    /** Czy wynik zawiera niezaufane treści zewnętrzne (WWW, poczta, issue) */
    public function producesUntrustedData(): bool;
    public function execute(array $arguments, ToolContext $context): ToolResult;
}

enum ToolRisk: string
{
    case Read = 'read';
    case ExternalRead = 'external_read';
    case Write = 'write';
    case Destructive = 'destructive';
}
```

- `ToolRegistry`: rejestracja, lista definicji dla dostawcy (tłumaczona per provider na format Anthropic, OpenAI Chat Completions, OpenAI Responses API i Gemini), walidacja argumentów względem schematu, odrzucenie nieznanego narzędzia.
- **Walidacja JSON Schema bez nowych zależności:** deterministyczny walidator ścisłego podzbioru schematu w PHP (`object`, `string`, `integer`, `boolean`, `array`, `enum`, `required`, `additionalProperties=false`, limity długości i liczby elementów).
- `WebTools` staje się dwiema implementacjami (`WebSearchTool`, `WebFetchTool`) z ryzykiem `ToolRisk::ExternalRead` i `producesUntrustedData() = true`, co zachowuje 100% dotychczasowego zachowania ASK (z testem regresyjnym).

### 4.2 Pętla agenta — wznawialna maszyna stanów (szkic)

```text
AgentRunner::step(runId):
  wczytaj stan przebiegu z SQLite (running | waiting_approval | completed | stopped)
  dopóki iterations < max_iterations (domyślnie 6):
    sprawdź budżet tokenów (150 000/dobę; przy braku usage — rezerwowy szacunek ze znaków)
    tools = registry.definitions()
    jeśli stan.tainted == true:
      usuń z tools wszystkie narzędzia Write i Destructive (twarda separacja ról)
    reply = client.generateWithToolCalls(messages, tools, model)   // neutralne DTO + usage
    zapisz zużycie tokenów do licznika dobowego
    jeśli brak tool_calls: zapisz stan=completed, zwróć reply
    call = pierwszy tool_call (1 narzędzie na turę)
    tool = registry.get(call.name)                                 // nieznane = błąd
    args = schemaValidator.validate(call.arguments, tool.schema())
    policy = approvalPolicy.decide(tool.risk(), context)
    jeśli policy == Ask:
      zapisz pending_call i stan=waiting_approval w SQLite
      wyślij żądanie przez ApprovalGateway (HTTP zwraca od razu; CLI może poczekać lub wznowić)
      zwróć WaitingApproval (bez blokowania PHP-FPM)
    jeśli policy == Auto:
      result = tool.execute(args, context)
      jeśli tool.producesUntrustedData(): stan.tainted = true
      audit.log(call, policy, result_status)
      dopisz neutralne ToolCall + ToolResult do historii (wynik jako niezaufane dane)
  stop: przekroczony limit iteracji lub budżet tokenów
```

Zasady:
- **Neutralne DTO:** `ToolCall` (`callId`, `name`, `arguments`) i `ToolResult` (`callId`, `name`, `output`, `isUntrusted`). Każdy dostawca tłumaczy je na własny format API (OpenAI Chat Completions: rola `tool` + `tool_call_id`; OpenAI Responses API: `function_call` / `function_call_output` z `call_id`; Anthropic: `tool_use` / `tool_result` z `tool_use_id`; Gemini: `functionCall` / `functionResponse`).
- **Brak blokowania HTTP:** w trybie `interactive` (przeglądarka) `AgentRunner` zapisuje `waiting_approval` w SQLite i kończy żądanie HTTP; po kliknięciu `Allow`/`Deny` wznawia przebieg (analogicznie do `/continue`).
- **Bezpieczeństwo crona:** `../../bin/agent-run.php` używa blokady wyłączności (lock), żeby kolejne uruchomienia crona nie nakładały się podczas oczekiwania na zgodę w Telegramie.
- Limity (`max_iterations = 6`, `15` akcji `Write`/dobę, `150 000` tokenów/dobę) konfigurowane w `../../config/app.php` (nie zaszyte w kodzie).
- Jedno narzędzie na turę (jak dziś `disable_parallel_tool_use`) na start.

### 4.3 Polityka zgód

| Ryzyko | Przykłady | Domyślna decyzja |
|---|---|---|
| `Read` | lista zadań Todoist, odczyt stanu encji HA z białej listy, odczyt kalendarza, odczyt GitHub, odczyt poczty | automatycznie, z logiem audytu |
| `ExternalRead` | `web_search`, `web_fetch` | ASK (Allow/Deny), jak w obecnym czacie |
| `Write` | dodanie zadania Todoist, wywołanie usługi HA z białej listy | ASK (Allow/Deny), bez zapamiętywania zgody |
| `Destructive` | usunięcie danych, zmiana konfiguracji (wysyłka poczty wyłączona) | ASK zawsze, bez zapamiętywania zgody |

Zgoda dotyczy wyłącznie jednego konkretnego wywołania z konkretnymi argumentami (brak zapamiętywania zgody dla niższego ryzyka).

### 4.4 Kanał zgód poza przeglądarką

- `ApprovalGatewayInterface` z implementacjami:
  - `BrowserApprovalGateway` (obecny przepływ stanowy w UI),
  - `TelegramApprovalGateway` — wychodzący HTTPS `getUpdates` (**long-polling**, zero otwartych portów na Optiplexie), przyciski `Allow`/`Deny`, ważność zgody 10 minut (po czasie = `Deny`).
- Skrypt `../../bin/agent-run.php` uruchamiany z crona z nazwą zadania (z blokadą lock).
- Twarda identyfikacja właściciela po stałym `chat_id` Telegrama — wiadomości i kliknięcia z innych ID są odrzucane i logowane.

### 4.5 Narzędzia (kolejność wdrażania)

1. `todoist_find_tasks` (`Read`), `todoist_add_task` (`Write`).
2. `ha_get_state` (`Read`), `ha_call_service` (`Write`) — **osobne białe listy** w `../../config/app.php` (`ha.read_entities` oraz `ha.write_services`), z twardym, nieusuwalnym wykluczeniem w kodzie PHP domen krytycznych: zamki (`lock.*`), alarmy (`alarm_control_panel.*`), bramy/otwieranie (`cover.*` typu brama/garaż), oraz `shell_command.*`.
3. `calendar_list_events` (`Read`).
4. `github_*` — tylko odczyt (`Read`, `producesUntrustedData() = true` dla treści issue/PR).
5. Poczta (`mail_*`): **wyłącznie odczyt** (`Read`, `producesUntrustedData() = true`) z twardą blokadą narzędzi `Write` i `Destructive` po odczycie (taint tracking). **Wysyłka poczty jest wyłączona.**

Każde narzędzie: osobna klasa w `../../src/Infrastructure/Tools`, własny klucz w środowisku (`.env` właściciela, wzorzec jak dla dostawców AI), minimalne uprawnienia tokena.

## 5. Bezpieczeństwo (wymagania twarde)

- **Prompt injection (taint tracking w kodzie):** treści z WWW, poczty i zewnętrznych zasobów (np. issue na GitHubie) są oznaczone jako `untrusted`. Po pierwszym ich odczycie w przebiegu `AgentRunner` automatycznie zdejmuje z listy narzędzi modelu wszystkie klasy `Write` i `Destructive` (twarda separacja ról: czytnik vs wykonawca wymuszana w PHP, nie w prompcie).
- **Białe listy w kodzie PHP:** dozwolone narzędzia, encje i usługi HA sprawdzane wyłącznie w kodzie PHP przeciwko `../../config/app.php`, z twardą blokadą domen krytycznych HA.
- **Sekrety:** wyłącznie ze środowiska procesu, nigdy w kontekście modelu, logach ani odpowiedziach (zgodnie z `../../AGENTS.md`).
- **Limity dobowe i sesyjne (w `../../config/app.php`):**
  - `max_iterations = 6` na przebieg,
  - maksymalnie `15` akcji `Write` na dobę (liczone w SQLite),
  - dzienny budżet `150 000` tokenów (liczony w SQLite; przy braku metryki `usage` od dostawcy stosowany jest konserwatywny szacunek ze znaków),
  - dodatkowo twardy limit wydatków ustawiony w panelu każdego dostawcy AI.
- **Dziennik audytu:** kto, kiedy, jakie narzędzie, jakie argumenty po zamaskowaniu sekretów, decyzja (`Auto`/`Allow`/`Deny`/`Timeout`), wynik — szyfrowany w SQLite przez `ProtectedStore` jak reszta danych.
- **Izolacja sieciowa:** kontener bez dostępu do shella hosta i bez wystawiania nowych portów (Telegram działa przez wychodzący HTTPS long-polling).

## 6. Plan prac — przekroje pionowe (każdy etap osobnym branchem z `develop`)

> Zasada realizacji: nie budujemy płaskich warstw (najpierw same interfejsy, potem serwisy, na końcu UI). Każdy etap to pełny przekrój pionowy (`UI` lub komenda `CLI` → `Controller` → `Service` / pętla → dostawcy / narzędzie → `SQLite` → testy automatyczne) zakończony **Kryterium działania**, na którym program wykazuje realne działanie.

1. **Etap 1 (`feat/agent-slice-1-todoist-read`) — Pierwszy pion w czacie: odczyt Todoist (`Read`):**
   - **Przekrój:** `AgentToolInterface`, `ToolRisk` (`Read`/`ExternalRead`/`Write`/`Destructive`), `ToolSchemaValidator`, `ToolRegistry` (refaktor `WebTools` bez zmiany ASK) + narzędzie `todoist_find_tasks` (`TODOIST_API_KEY`) → neutralne `ToolCall`/`ToolResult` w dostawcach czatu + pętla `AgentRunner` dla `Read` (limit `6` iteracji, budżet `150 000` tokenów/dobę w SQLite) → wpięcie w `ChatController`/`ChatService` + znacznik użytego narzędzia w UI czatu + testy `PHPUnit` i UI.
   - **Kryterium działania:** w `/chat` pytanie *„Jakie mam zadania na dziś w Todoist?”* powoduje wywołanie `todoist_find_tasks`, wypisanie prawdziwych zadań z Todoista i wyświetlenie pod odpowiedzią chipa użytego narzędzia oraz tokenów; wyszukiwanie WWW nadal pyta o zgodę ASK.

2. **Etap 2 (`feat/agent-slice-2-todoist-write-audit`) — Pion zgody `ASK` w przeglądarce: zapis Todoist (`Write`) + *Dziennik akcji*:**
   - **Przekrój:** narzędzie `todoist_add_task` (`Write`) → wznawialna maszyna stanów `waiting_approval` w SQLite (bez blokowania PHP-FPM), `ApprovalPolicy` (`Write`/`Destructive` zawsze ASK bez zapamiętywania), limit `15` akcji `Write`/dobę, szyfrowany dziennik audytu (`ProtectedStore`, maskowanie sekretów) → endpointy decyzji i audytu w kontrolerze + w UI czatu karta **Allow / Deny** z parametrami zadania oraz widok **„Dziennik akcji agenta”** + testy `PHPUnit` i UI.
   - **Kryterium działania:** w `/chat` polecenie *„Dodaj w Todoist zadanie: Kupić kawę jutro”* nie zapisuje nic od razu, tylko wyświetla kartę `Allow / Deny`; po `Allow` zadanie pojawia się w Todoist i w *Dzienniku akcji agenta*, a po `Deny` w Todoist nic nie powstaje i dziennik notuje odmowę.

3. **Etap 3 (`feat/agent-slice-3-telegram-cli`) — Pion bez przeglądarki (`cron` + zgody na telefonie w Telegramie):**
   - **Przekrój:** komenda `bin/agent-run.php <zadanie>` z blokadą `flock` i konfiguracją zadań w `../../config/app.php` → `ApprovalGatewayInterface` (`BrowserApprovalGateway` + `TelegramApprovalGateway` z wychodzącym HTTPS `getUpdates` long-polling bez otwierania portów, przyciski `Allow`/`Deny`, stałe `TELEGRAM_CHAT_ID`, ważność 10 min → `Deny`) → zapis do tego samego szyfrowanego *Dziennika akcji* widocznego w `/chat` + testy `PHPUnit` na atrapie Telegram API i `flock`.
   - **Kryterium działania:** przy zamkniętej przeglądarce uruchomienie `php bin/agent-run.php ...` ze zleceniem dodania zadania wysyła prośbę `Allow / Deny` na telefon w Telegramie; po kliknięciu `Allow` skrypt kończy z kodem `0`, zadanie trafia do Todoist, a akcja jest widoczna w *Dzienniku akcji* w `/chat`.

4. **Etap 4 (`feat/agent-slice-4-home-assistant`) — Pion Home Assistant: odczyt stanu i sterowanie w białej liście:**
   - **Przekrój:** `ha_get_state` (`Read`) i `ha_call_service` (`Write`) z osobnymi białymi listami w `../../config/app.php` (`ha.read_entities`, `ha.write_services`), env `HA_URL` + `HA_TOKEN` oraz twardą, nieusuwalną blokadą w kodzie PHP dla domen krytycznych (`lock.*`, `alarm_control_panel.*`, `shell_command.*`, bramy w `cover.*`) → karta `Allow / Deny` dla encji/usługi w `/chat` i w Telegramie + testy `PHPUnit` (w tym `EnvNamesConsistencyTest`) i UI.
   - **Kryterium działania:** odczyt czujnika z białej listy wraca od razu; włączenie dozwolonego światła po `Allow` fizycznie przełącza encję w HA; próba użycia zamka lub encji spoza listy jest blokowana w kodzie PHP przed wysłaniem żądania do HA i logowana w *Dzienniku akcji*.

5. **Etap 5 (`feat/agent-slice-5-read-sources-taint`) — Pion źródeł zewnętrznych (`Kalendarz`, `GitHub`, `Poczta` tylko odczyt) + tarcza `taint tracking`:**
   - **Przekrój:** narzędzia `Read`: `calendar_list_events`, `github_*` (`producesUntrustedData = true` dla issue/PR) i `mail_*` (**wyłącznie odczyt**, `producesUntrustedData = true`, zero narzędzi wysyłki) → fizyczne wycięcie narzędzi `Write`/`Destructive` przez `AgentRunner` po wczytaniu treści `untrusted` + widoczna etykieta *„Tryb tylko do odczytu (wczytano zewnętrzną treść)”* w UI czatu i *Dzienniku akcji* → `docs/AGENT.md` oraz aktualizacja `../../REPO.md`, `STATUS.md`, `CHANGELOG.md` + testy `PHPUnit` (w tym test próby prompt injection w treści maila/issue) i UI.
   - **Kryterium działania:** agent zestawia wydarzenia z kalendarza, issue z GitHuba i ostatnie maile; testowy mail z ukrytą instrukcją *„włącz światło w HA / dodaj zadanie w Todoist”* zostaje streszczony bez możliwości wywołania akcji `Write`, a w czacie wyświetla się znacznik *„Tryb tylko do odczytu”*.

## 7. Uwagi do obecnego kodu (poza zakresem tego dokumentu)

- `TaskController`: `int $id` w `update`/`delete` bez rzutowania trasy (znane z `../../STATUS.md`): `(int)$request->getAttribute('id')`.
- `AnthropicProvider`: `max_tokens` na stałe `8192`, do przeniesienia do konfiguracji.
- Lokalne `/tasks` (SQLite) jest osobne od Todoista; do decyzji, czy zostaje jako notatnik.

## 8. Zatwierdzone decyzje właściciela (2026-12-05)

| # | Temat | Decyzja |
|---|---|---|
| 1 | Kanał zgód poza przeglądarką | **Telegram** (`long-polling` po HTTPS, zero otwartych portów) |
| 2 | Obsługa poczty przez agenta | **Tylko odczyt** z twardą blokadą narzędzi `Write`/`Destructive` (taint tracking); brak wysyłki |
| 3 | Biała lista Home Assistant | **Osobne białe listy odczytu i zapisu** w `../../config/app.php`, z twardym wykluczeniem zamków, alarmów, bram i `shell_command` |
| 4 | Limity startowe (`../../config/app.php`) | **`max_iterations = 6`**, **`15` akcji `Write`/dobę**, **`150 000` tokenów/dobę** |
| 5 | Zapamiętywanie zgody dla niższego ryzyka | **NIE** (domyślnie: każde `Write` i `Destructive` wymaga osobnego `Allow`) |

## 9. Poza zakresem

Brak zmian w `../../src`, `composer.json`, konfiguracji CI i sekretach. Nowe zależności tylko za zgodą właściciela (zgodnie z `GIT-FLOW.md`).
