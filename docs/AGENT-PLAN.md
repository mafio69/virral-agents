# AGENT-PLAN: od czatu do agenta z narzędziami

Status: propozycja do decyzji właściciela. Dokument nie zmienia kodu `src/`.
Stan wyjściowy: `develop` @ 278fcfb, README v1.0.0, STATUS z 2026-11-22.

## 1. Cel

Rozbudować Virral Agents z prywatnego czatu AI do agenta, który może korzystać z narzędzi
(Todoist, Home Assistant, kalendarz, poczta, GitHub) na serwerze Optiplex, także bez otwartej
przeglądarki (cron), przy zachowaniu zasad bezpieczeństwa projektu: zgoda użytkownika na
każdą ryzykowną akcję, szyfrowanie danych, brak sekretów w repozytorium i w kontekście modelu.

## 2. Co już jest (do wykorzystania)

- `ChatProviderInterface`, `ProviderRegistry` i dostawcy: Anthropic, Gemini, OpenAI, OpenRouter, DeepSeek, Z.ai (osobny rejestr modeli), OVH.
- `ToolCallingClientInterface::generateWithTools()` - zaczątek ogólnego tool callingu.
- `WebTools` (`web_search`, `web_fetch`) z ostrą walidacją argumentów (`WebTools::request()` odrzuca nieznane klucze).
- Przepływ ASK: `/research/actions`, `/research/decisions` (Allow/Deny) - model tylko proponuje, wykonanie po zgodzie.
- `AnthropicProvider::generateWebReply()` zwraca `AiReply` z `webRequest` zamiast wykonywać narzędzie.
- Wyniki z WWW oznaczone w prompcie jako niezaufane dane, nie instrukcje (`ChatReplyGenerator`).
- Szyfrowanie pól (XChaCha20-Poly1305), `SecretService`, Langfuse (ślad tury bez treści), `HistoryCompactor`.

## 3. Czego brakuje

1. Ogólny rejestr narzędzi (dziś `WebTools` jest na sztywno).
2. Pętla agenta z limitem iteracji i budżetem tokenów.
3. Poziomy ryzyka narzędzi i polityka zgód.
4. Kanał zgód poza przeglądarką (Telegram lub Discord) oraz uruchamianie z crona.
5. Jednolity kontrakt tool callingu we wszystkich dostawcach (dziś `generateWebReply` ma tylko Anthropic).
6. Narzędzia do usług zewnętrznych.
7. Dziennik audytu wykonanych akcji.

## 4. Proponowana architektura

### 4.1 Interfejs narzędzia (szkic)

```php
interface AgentToolInterface
{
    public function name(): string;
    public function description(): string;
    /** JSON Schema parametrów, additionalProperties=false */
    public function schema(): array;
    public function risk(): ToolRisk;           // Read | Write | Destructive
    public function execute(array $arguments, ToolContext $context): ToolResult;
}

enum ToolRisk: string { case Read = 'read'; case Write = 'write'; case Destructive = 'destructive'; }
```

`ToolRegistry`: rejestracja, lista definicji dla dostawcy (format Anthropic i OpenAI-compatible, jak dziś w `WebTools::definitions()/compat()`), walidacja argumentów względem schematu, odrzucenie nieznanego narzędzia.
`WebTools` staje się dwiema implementacjami (`WebSearchTool`, `WebFetchTool`) bez zmiany zachowania ASK.

### 4.2 Pętla agenta (szkic)

```
AgentRunner::run(task, model, limits):
  repeat do max_iterations:
    reply = client.generateWithTools(messages, registry.definitions(), model)
    if reply has no tool_calls: return reply
    for call in reply.tool_calls:
       tool = registry.get(call.name)           // nieznane = błąd
       args = validate(call.arguments, tool.schema())
       policy = ApprovalPolicy.decide(tool.risk(), context)
       if policy == Auto:    result = tool.execute(args)
       if policy == Ask:     result = ApprovalGateway.request(call) -> Allow => execute, Deny => 'denied'
       audit.log(call, policy, result_status)
       messages += tool_result(result)          // wynik jako niezaufane dane
  stop: przekroczony limit iteracji lub budżet tokenów
```

Zasady:
- `max_iterations` i dzienny budżet tokenów w `config/app.php` (nie w kodzie).
- Jedno narzędzie na turę (jak dziś `disable_parallel_tool_use`) na start.
- Tryb pracy `interactive` (przeglądarka) i `headless` (cron).

### 4.3 Polityka zgód

| Ryzyko | Przykłady | Domyślna decyzja |
|---|---|---|
| Read | lista zadań, odczyt stanu encji HA, odczyt kalendarza | automatycznie, z logiem |
| Write | dodanie zadania, zapis notatki, ustawienie encji w białej liście | ASK (Allow/Deny) |
| Destructive | usunięcie, wysłanie maila, płatność, zmiana konfiguracji | ASK zawsze, bez opcji zapamiętania zgody |

Zgoda dotyczy konkretnego wywołania z konkretnymi argumentami, tak jak dziś dla wyszukiwania.

### 4.4 Kanał zgód poza przeglądarką

- `ApprovalGatewayInterface` z implementacjami: `BrowserApprovalGateway` (obecny przepływ) i `TelegramApprovalGateway` lub `DiscordApprovalGateway` (przyciski Allow/Deny, ważność zgody np. 10 minut, po czasie = Deny).
- Skrypt `bin/agent-run.php` uruchamiany z crona z nazwą zadania.
- Identyfikacja użytkownika kanału zgód po stałym ID, inne ID ignorowane.

### 4.5 Narzędzia (kolejność wdrażania)

1. `todoist_find_tasks` (Read), `todoist_add_task` (Write).
2. `ha_get_state` (Read), `ha_call_service` (Write) tylko dla białej listy encji i usług w configu.
3. `calendar_list_events` (Read).
4. `github_*` tylko odczyt.
5. Poczta: odczyt, a wysyłka jako Destructive. Wymaga osobnej decyzji właściciela.

Każde narzędzie: osobna klasa w `src/Infrastructure/Tools/`, własny klucz w środowisku (`.env` właściciela, wzorzec jak dla dostawców AI), minimalne uprawnienia tokena.

## 5. Bezpieczeństwo (wymagania twarde)

- Prompt injection: treści z WWW, poczty i dokumentów to niezaufane dane. Wywołanie, które czyta takie treści, nie dostaje narzędzi Write i Destructive (separacja ról: czytnik vs wykonawca).
- Biała lista narzędzi i encji sprawdzana w kodzie PHP, nie w prompcie.
- Sekrety wyłącznie z środowiska procesu, nigdy w kontekście modelu, logach ani odpowiedziach (zgodnie z `AGENTS.md`).
- Limity: iteracje, tokeny, liczba akcji Write na dobę, limit wydatków u dostawców.
- Dziennik audytu (kto, kiedy, jakie narzędzie, jakie argumenty po zamaskowaniu sekretów, decyzja, wynik), szyfrowany jak reszta danych.
- Izolacja: kontener bez dostępu do shella hosta i bez wystawiania nowych portów.

## 6. Plan prac (kolejne zadania, każde osobnym branchem z `develop`)

1. `ToolRisk`, `AgentToolInterface`, `ToolRegistry` + testy PHPUnit; refaktor `WebTools` bez zmiany zachowania.
2. `AgentRunner` z limitami + testy z atrapą klienta (bez prawdziwych dostawców).
3. Ujednolicenie tool callingu: kontrakt dla OpenAI-compatible (Z.ai, DeepSeek, OpenRouter), Gemini i Anthropic.
4. `ApprovalPolicy` + dziennik audytu (migracja SQLite, szyfrowanie pól).
5. Narzędzia Todoist (Read, potem Write).
6. `bin/agent-run.php` + `TelegramApprovalGateway`.
7. Narzędzia Home Assistant z białą listą.
8. Kalendarz, GitHub (odczyt). Poczta po osobnej decyzji.
9. Dokumentacja: `docs/AGENT.md` (konfiguracja), aktualizacja `REPO.md`, `STATUS.md`, `CHANGELOG.md`.

## 7. Uwagi do obecnego kodu (poza zakresem tego dokumentu)

- `TaskController`: `int $id` w `update`/`delete` bez rzutowania trasy (znane z STATUS.md): `(int)$request->getAttribute('id')`.
- `AnthropicProvider`: `max_tokens` na stałe 8192, do przeniesienia do konfiguracji.
- Lokalne `/tasks` (SQLite) jest osobne od Todoista; do decyzji, czy zostaje jako notatnik.

## 8. Decyzje potrzebne od właściciela

1. Kanał zgód: Telegram czy Discord.
2. Czy poczta w ogóle ma być obsługiwana przez agenta, a jeśli tak, to czy tylko odczyt.
3. Które encje i usługi Home Assistant trafiają na białą listę.
4. Limity: maksymalna liczba iteracji, dzienny budżet tokenów, dzienny limit akcji Write.
5. Czy zgoda może być zapamiętana dla niskiego ryzyka (domyślnie: nie).

## 9. Poza zakresem

Brak zmian w `src/`, `composer.json`, konfiguracji CI i sekretach. Nowe zależności tylko za zgodą właściciela (zgodnie z `GIT-FLOW.md`).
