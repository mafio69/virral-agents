# Audyt integracji AI oraz plan napraw i optymalizacji (`virral-agents`)

## 1. Diagnoza błędu ze zrzutu ekranu (`IMG_1973.png`)

Na przesłanym zrzucie ekranu z `agents.dom.virral.tech` (iOS Safari, tryb `Moi Agenci`, dostawca `Google / Gemini`) widoczny jest złożony komunikat składający się z dwóch części:

1. **Błąd (`state.error`):** *„Nie udało się odebrać odpowiedzi. Błąd połączenia z aplikacją. Treść wiadomości została zachowana.”* — wygenerowany w [`chat-controller.js`](file:///home/antigravity/virral-agents/public/ui/chat/chat-controller.js#L281), gdy `fetch()` w [`chat-api.js`](file:///home/antigravity/virral-agents/public/ui/chat/chat-api.js#L47-L55) został przerwany na warstwie sieciowej (`status = 0`, `reason = 'app_unreachable'`).
2. **Powiadomienie (`state.notice`):** *„Serwer nadal przetwarza tę wiadomość. Sprawdź zapis za chwilę.”* — wygenerowane ułamek sekundy później przez `reconcileDelivery()` w [`chat-controller.js`](file:///home/antigravity/virral-agents/public/ui/chat/chat-controller.js#L295-L322), które odpytało `GET /api/chats/{id}` (HTTP `200 OK`) i zobaczyło zapisaną wiadomość użytkownika ze statusem `reply_status = 'running'`.

```mermaid
sequenceDiagram
    participant UI as "iOS Safari (chat-controller.js)"
    participant Proxy as "Reverse Proxy / Traefik / NAT"
    participant FPM as "PHP-FPM (ChatService + AgentRunner)"
    participant AI as "Gemini API + Narzędzia (iCal / IMAP / Todoist)"

    UI->>Proxy: POST /api/chats/{id}/messages
    Proxy->>FPM: Przekazanie żądania (0 bajtów odpowiedzi w trakcie pracy)
    FPM->>AI: 1. GET /models (brak cache katalogu!)
    FPM->>AI: 2. Tura 1 Gemini -> calendar_list_events (.ics HTTP)
    FPM->>AI: 3. Tura 2 Gemini -> mail_list_recent (IMAP SEARCH ALL + 10x FETCH)
    FPM->>AI: 4. Tura 3-4 Gemini -> mail_read + todoist_find_tasks
    Note over UI,Proxy: ~60-100 s ciszy na gnieździe TCP (brak keep-alive / SSE)<br/>Proxy lub iOS (6% baterii) zrywa połączenie HTTP!
    Proxy--xUI: Zerwanie połączenia -> fetch() rzuca wyjątek (app_unreachable)
    UI->>Proxy: reconcileDelivery() -> GET /api/chats/{id}
    Proxy->>FPM: Odczyt z SQLite (inny worker PHP-FPM)
    FPM-->>UI: 200 OK (reply_status = "running")
    Note over UI: Czerwony błąd + ręczny przycisk "Sprawdź zapis" (brak auto-pollingu)
    FPM->>AI: 5. Tura 5 Synteza odpowiedzi (do 16 384 tokenów + thinking)
```

> [!IMPORTANT]
> Wysłany prompt jednocześnie żądał **3 różnych integracji** (Kalendarz + Gmail P1–P3 + Todoist) **oraz wygenerowania co najmniej 3 obrazków**. Ponieważ aplikacja przetwarza całą wieloetapową pętlę agenta synchronicznie w jednym, całkowicie milczącym żądaniu `POST` (bez wysłania choćby 1 bajtu przez 60–180 sekund), zewnętrzne reverse proxy (Traefik / Cloudflare) lub iOS Safari zrywa bezczynne połączenie zanim PHP-FPM zakończy pętlę.

Dodatkowo ten sam prompt ujawnia **konflikt architektoniczny w [`GeminiProvider.php`](file:///home/antigravity/virral-agents/src/Infrastructure/AI/GeminiProvider.php#L107-L108)**:
- przy wyborze modelu obrazkowego (`gemini-*-image*`) flaga `$hasTools = !$tools->isEmpty() && !$imageOutput` **całkowicie wyłącza narzędzia agenta** (brak dostępu do Kalendarza, Gmaila i Todoista), a wygenerowanie kilku obrazów PNG w base64 w jednej odpowiedzi przekracza limit `maxResponseBytes = 12 MB` w [`ProviderTransport.php`](file:///home/antigravity/virral-agents/src/Infrastructure/AI/ProviderTransport.php#L89-L94), powodując `invalid_response`;
- przy wyborze modelu tekstowego (`gemini-2.5-pro` / `gemini-3-*`) model wykonuje 4–6 sekwencyjnych tur z długim myśleniem (*thinking tokens*), przekraczając czas utrzymania połączenia przez proxy/telefon.

---

## 2. Zidentyfikowane przyczyny „wysypek” i wąskie gardła w kodzie

### Priorytet P0 — Bezpośrednie przyczyny awarii i blokad rozmów

| ID | Obszar / Pliki | Diagnoza problemu w kodzie | Skutek dla użytkownika |
|---|---|---|---|
| **P0.1** | **Milczący POST, brak `ignore_user_abort` i brak auto-pollingu**<br>[`ChatController.php`](file:///home/antigravity/virral-agents/src/Controller/ChatController.php#L54-L62), [`chat-controller.js`](file:///home/antigravity/virral-agents/public/ui/chat/chat-controller.js#L273-L331) | Żądanie `POST /api/chats/{id}/messages` nie wysyła żadnych danych przez cały czas trwania pętli agenta (do 6–8 iteracji × 300 s). Brak `ignore_user_abort(true)` w PHP. Po zerwaniu połączenia UI pokazuje czerwony błąd zamiast przejść w automatyczny polling do czasu zmiany `reply_status` z `running` na `done`/`failed`. | Częste zrywanie połączeń na telefonie i za reverse proxy przy dłuższych zadaniach agenta / modelach *thinking*. |
| **P0.2** | **Martwe blokady `reply_status = 'running'` w SQLite**<br>[`MigrationRunner.php`](file:///home/antigravity/virral-agents/src/Infrastructure/Database/MigrationRunner.php#L68-L73), [`ChatRepository.php`](file:///home/antigravity/virral-agents/src/Repository/ChatRepository.php#L111-L142), [`ChatService.php`](file:///home/antigravity/virral-agents/src/Service/ChatService.php#L204-L257) | Tabela `chat_reply_attempts` nie posiada znacznika `started_at`, a PHP nie rejestruje `register_shutdown_function`. Gdy worker PHP-FPM zginie przez Fatal Error (OOM / timeout) lub restart kontenera podczas deployu, `catch (\Throwable)` się nie wykonuje i rekord zostaje w stanie `running` **na zawsze**. | Trwałe zablokowanie rozmowy: nie da się wysłać nowej wiadomości (`deliveryUncertain = true`), ani kliknąć `Ponów` (`claimRetry` wymaga `failed`). |
| **P0.3** | **OpenAI Responses API (`gpt-5`, `o3`, `o4-mini`) ze `store: false` wysypuje 2. turę narzędzi**<br>[`OpenAiProvider.php`](file:///home/antigravity/virral-agents/src/Infrastructure/AI/OpenAiProvider.php#L73-L140) | Przy `'store' => false` modele rozumujące OpenAI wymagają odesłania elementów `reasoning` (`include: ['reasoning.encrypted_content']`) wraz z `function_call`. Obecnie `OpenAiProvider` odsyła wyłącznie `function_call` i `function_call_output`, co w 2. iteracji kończy się `HTTP 400` z OpenAI. Brak też obsługi `status === 'incomplete'` (`max_output_tokens`) oraz `type === 'refusal'`. | Gwarantowany błąd `connection_failed` / `invalid_response` przy wywołaniach narzędzi na modelach reasoning OpenAI. |
| **P0.4** | **Gemini 2.5 / 3.x: gubienie `thoughtSignature` na partach `thought` oraz porzucanie równoległych `functionCall`**<br>[`GeminiProvider.php`](file:///home/antigravity/virral-agents/src/Infrastructure/AI/GeminiProvider.php#L219-L243) | Pętla `foreach ($parts as $part)` robi `continue` na `part['thought'] === true` (tracąc `thoughtSignature`, jeśli przyszedł na parcie myślenia) oraz natychmiastowe `return` na **pierwszym** `functionCall`, porzucając pozostałe wywołania narzędzi z tej samej odpowiedzi. Dodatkowo `MALFORMED_FUNCTION_CALL` i blokady bezpieczeństwa rzucają ogólne `invalid_response`. | `HTTP 400` (*missing thought_signature*) w Gemini 3 lub wymuszenie 4–6 sekwencyjnych tur zamiast jednej tury zbiorczej. |
| **P0.5** | **Sąsiednie wiadomości `role: 'user'` po kompaktowaniu i syntezie**<br>[`HistoryCompactor.php`](file:///home/antigravity/virral-agents/src/Service/HistoryCompactor.php#L29-L53), [`AnthropicProvider.php`](file:///home/antigravity/virral-agents/src/Infrastructure/AI/AnthropicProvider.php#L119-L206), [`GeminiProvider.php`](file:///home/antigravity/virral-agents/src/Infrastructure/AI/GeminiProvider.php#L280-L304), [`AgentRunner.php`](file:///home/antigravity/virral-agents/src/Service/AgentRunner.php#L395-L400) | `HistoryCompactor` wycina odpowiedzi asystenta ze starszych tur (`> 8`) oraz chipy `approval_request`, zostawiając ciągi `user, user, user`. Ponadto `AgentRunner` przy `$forceSynthesis` dokleja wiadomość `user` bezpośrednio po `tool_result` (który w Anthropic ma również `role: 'user'`). Tylko `OpenRouterProvider` ma `normalizeMessages()` scalające sąsiednie role — brak go w `AnthropicProvider`, `GeminiProvider::reply()` i `DeepSeekProvider`. | Odrzucanie dłuższych rozmów (>8 tur), rozmów po pytaniach WWW ASK oraz 6. iteracji syntezy błędem `HTTP 400` (`connection_failed`). |
| **P0.6** | **Brak samonaprawy wywołań narzędzi — każdy błąd argumentów LLM wywala całą rozmowę (`HTTP 503`)**<br>[`ToolCallParser.php`](file:///home/antigravity/virral-agents/src/Infrastructure/AI/ToolCallParser.php#L17-L33), [`ToolSchemaValidator.php`](file:///home/antigravity/virral-agents/src/Infrastructure/Tools/ToolSchemaValidator.php#L39-L156) | Gdy model wyśle `null` w opcjonalnym polu (częste w Gemini i OpenAI, np. `{"filter": null}`), liczbę jako string (`"10"`), lub halucynuje nazwę narzędzia (np. `generate_image`), `ToolCallParser::parse()` rzuca `AiConnectionException('invalid_response')`. Cały przebieg kończy się `HTTP 503`, a pobrane wcześniej dane z narzędzi przepadają. | Częste wysypki `invalid_response` przy złożonych promptach, mimo że model po otrzymaniu `ToolResult(status: 'error')` sam poprawiłby wywołanie w kolejnym kroku. |

---

### Priorytet P1 — Odporność transportu, diagnostyka i zasoby serwera

| ID | Obszar / Pliki | Diagnoza problemu w kodzie | Skutek dla użytkownika |
|---|---|---|---|
| **P1.1** | **Brak retry na `429`, `529` (Anthropic), `500`/`504` i błędy sieciowe w `ProviderTransport`**<br>[`ProviderTransport.php`](file:///home/antigravity/virral-agents/src/Infrastructure/AI/ProviderTransport.php#L57-L128) | `ProviderTransport` (używany przez Gemini, Anthropic, OpenAI, OpenRouter, DeepSeek) ponawia wyłącznie `502` i `503` ze stałym opóźnieniem `1000 ms`. Nie obsługuje `429` z `Retry-After` (częste przy szybkich iteracjach pętli agenta), `529 Overloaded` (Anthropic — wpada w `connection_failed` bez retry!) ani chwilowych zerwań TLS (`ConnectException`). | Chwilowe przeciążenie API dostawcy w 3. lub 4. iteracji agenta niszczy całe zadanie zamiast odczekać 1–3 s z exponential backoff + jitter. |
| **P1.2** | **Efekt „poison pill” w `listModels()` dla OpenAI i Anthropic**<br>[`OpenAiProvider.php`](file:///home/antigravity/virral-agents/src/Infrastructure/AI/OpenAiProvider.php#L43-L47), [`AnthropicProvider.php`](file:///home/antigravity/virral-agents/src/Infrastructure/AI/AnthropicProvider.php#L47-L51) | Jeśli API `/v1/models` zwróci choć jeden model o nietypowym ID (np. model fine-tuned `ft:gpt-4o:...` zawierający `:` w OpenAI albo nowy wpis bez prefiksu `claude-` w Anthropic), pętla rzuca `AiConnectionException('invalid_response')` zamiast pominąć wpis (`continue`, jak robi to `OpenRouterProvider`). | Całkowita blokada wyboru modelu i wysyłania wiadomości u danego dostawcy po pojawieniu się jednego niestandardowego wpisu w API. |
| **P1.3** | **Synchroniczne `GET /models` do zewnętrznego API przy KAŻDEJ wiadomości**<br>[`ChatService.php`](file:///home/antigravity/virral-agents/src/Service/ChatService.php#L508-L516), [`ProviderRegistry.php`](file:///home/antigravity/virral-agents/src/Infrastructure/AI/ProviderRegistry.php#L49-L61) | `ProviderRegistry::resolve()` nie ma cache'u dyskowego TTL (ma go tylko `ZaiModelCatalogue`). Każde `createChat`, `addMessage`, `retryMessage` i `continueMessage` odpytuje na żywo endpoint `/models` Google/OpenAI/Anthropic/OpenRouter. | Dodatkowe 0,4–2,0 s opóźnienia na start każdego żądania i awaria czatu, gdy endpoint katalogu dostawcy chwilowo zwolni. |
| **P1.4** | **Utrata diagnostyki błędów AI i brak `output_limit` w UI**<br>[`AiConnectionException.php`](file:///home/antigravity/virral-agents/src/Exception/AiConnectionException.php#L9-L15), [`GeminiProvider.php`](file:///home/antigravity/virral-agents/src/Infrastructure/AI/GeminiProvider.php#L262-L267), [`middleware.php`](file:///home/antigravity/virral-agents/src/middleware.php#L79-L90), [`chat-api.js`](file:///home/antigravity/virral-agents/public/ui/chat/chat-api.js#L1-L10) | `GeminiProvider` przekazuje tablicę metadanych (`finish_reason`, `thoughts_tokens`, `output_tokens`) jako 2. argument `AiConnectionException`, ale konstruktor przyjmuje tylko 1 argument (`$reason`) i bezgłośnie gubi kontekst. W `ProviderTransport` błędy `HTTP 400` dostawcy wpadają w `connection_failed` bez logowania kodu HTTP upstreamu. W `chat-api.js` brakuje mapowania dla `output_limit` oraz `bad_request`. | W logach brak bezpiecznych metadanych pozwalających odróżnić błąd payloadu (`HTTP 400`) od awarii sieci, a UI pokazuje ogólny błąd serwera po przekroczeniu limitu tokenów wyjścia. |
| **P1.5** | **Wyczerpywanie puli PHP-FPM, pamięć i blokady SQLite**<br>[`Dockerfile`](file:///home/antigravity/virral-agents/docker/Dockerfile), [`php-fpm-env.conf`](file:///home/antigravity/virral-agents/docker/php-fpm-env.conf), [`ConnectionFactory.php`](file:///home/antigravity/virral-agents/src/Infrastructure/Database/ConnectionFactory.php#L23-L33) | Domyślna pula `php:8.4-fpm` (`pm.max_children = 5`) przy 60–180 s żądaniach agenta szybko ulega wysyceniu. Domyślne `memory_limit = 128M` jest niebezpiecznie niskie dla odpowiedzi Gemini z obrazami base64 (do 12 MB JSON + walidacja + szyfrowanie libsodium). SQLite działa bez `PRAGMA journal_mode = WAL`. | Przy kilku równoległych operacjach mogą występować zawieszenia odczytów, OOM workera lub błędy `SQLITE_BUSY`. |

---

### Priorytet P2 — Optymalizacja szybkości, kosztów tokenów i narzędzi

| ID | Obszar / Pliki | Diagnoza problemu w kodzie | Potencjał optymalizacji |
|---|---|---|---|
| **P2.1** | **Brak obsługi wielu `toolCalls` w jednej turze `AgentRunner`**<br>[`AgentRunner.php`](file:///home/antigravity/virral-agents/src/Service/AgentRunner.php#L401-L611), [`AgentModelReply.php`](file:///home/antigravity/virral-agents/src/Dto/Agent) | Wymuszenie 1 narzędzia na turę (`parallel_tool_calls: false` / `disable_parallel_tool_use: true` / ucinanie w Gemini) sprawia, że pobranie Kalendarza + Gmaila + Todoista wymaga minimum 4 pełnych wywołań LLM zamiast 2. | **50–65% krótszy czas odpowiedzi** i **~40% mniejsze zużycie tokenów** dzięki wykonaniu kompletu narzędzi `Read` w jednej iteracji. |
| **P2.2** | **N+1 komend i `UID SEARCH ALL` w kliencie IMAP Gmaila**<br>[`ImapReadOnlyClient.php`](file:///home/antigravity/virral-agents/src/Infrastructure/Mail/ImapReadOnlyClient.php#L31-L103) | `UID SEARCH ALL` pobiera wszystkie UID-y w historii skrzynki, po czym wykonuje 10–30 osobnych synchronicznych komend `UID FETCH` przez TLS i rozłącza gniazdo po każdym narzędziu (`mail_list_recent`, `mail_read`). | **3–5× szybszy odczyt poczty** dzięki pobraniu zakresu ostatnich wiadomości jednym zbiorczym `FETCH` oraz współdzieleniu sesji IMAP w trakcie jednego uruchomienia agenta. |
| **P2.3** | **Pobieranie wielomegowych plików `.ics` i brak budżetu rozmiaru wyników narzędzi**<br>[`CalendarListEventsTool.php`](file:///home/antigravity/virral-agents/src/Infrastructure/Tools/CalendarListEventsTool.php#L140-L169) | Brak krótkiego cache'u (np. 60–120 s) i limitu rozmiaru pobieranego strumienia `.ics` oraz brak globalnego limitu znaków pojedynczego wyniku narzędzia w `AgentRunner`. | Mniejsze opóźnienia przy kolejnych pytaniach do kalendarza i ochrona przed nagłym rozrostem kontekstu promptu. |

---

## 3. Proponowany plan napraw i optymalizacji (5 etapów)

Plan został podzielony na bezpieczne, niezależnie testowalne etapy zgodne z architekturą projektu (z zachowaniem pełnej izolacji `taint tracking`, szyfrowania `ProtectedStore` oraz zasady nieumieszczania treści i sekretów w logach).

### Etap 1 (P0): Odporność połączenia klient–serwer, eliminacja martwych blokad `running` i konfiguracja runtime
1. **Niezawodne dokańczanie pracy w tle i odzyskiwanie połączenia w UI (rozwiązanie problemu ze zrzutu `IMG_1973.png`):**
   - **Wariant rekomendowany (hybrydowy — zero zmian w konfiguracji zewnętrznego Traefika/Cloudflare):**
     - Włączenie `ignore_user_abort(true)` na starcie akcji generujących odpowiedź AI (`addMessage`, `retryMessage`, `continueMessage`, `decideAgentApproval`), aby zerwanie gniazda przez telefon/proxy nie przerywało zapisu gotowej odpowiedzi do SQLite.
     - Dodanie w [`chat-controller.js`](file:///home/antigravity/virral-agents/public/ui/chat/chat-controller.js) **automatycznego pollingu z backoffem** (co `2.5 s -> 4 s -> 6 s`) oraz obsługi zdarzenia `visibilitychange` (powrót do karty na iOS), gdy `reconcileDelivery()` wykryje `reply_status === 'running'`. Zamiast czerwonego komunikatu błędu połączenia UI pokaże spokojny status postępu (*„Połączenie zostało przerwane, ale serwer kończy przygotowywać odpowiedź — odbieram wynik…”*) i automatycznie dociągnie odpowiedź zaraz po jej zapisaniu.
   - *(Opcjonalnie / docelowo)* Dodanie endpointu strumieniującego **SSE (`text/event-stream`)** z lekkimi ramkami `: keepalive\n\n` co 10 s oraz zdarzeniami postępu narzędzi (`tool_started: calendar_list_events`, `tool_finished: mail_list_recent`), co zapobiega zrywaniu połączenia przez proxy i daje podgląd postępu na żywo.
2. **Wygaszanie osieroconych blokad `chat_reply_attempts`:**
   - Migracja SQLite dodająca `started_at INTEGER` do `chat_reply_attempts` + `register_shutdown_function` oznaczający próbę jako `failed` przy błędzie krytycznym workera + automatyczne oznaczanie rekordów `running` starszych niż `420 s` jako `failed` podczas odczytu/ponowienia.
3. **Wzmocnienie SQLite i PHP-FPM:**
   - Dodanie `PRAGMA journal_mode = WAL;` oraz `PRAGMA synchronous = NORMAL;` w [`ConnectionFactory.php`](file:///home/antigravity/virral-agents/src/Infrastructure/Database/ConnectionFactory.php).
   - Jawne ustawienie w konfiguracji PHP-FPM (`../../docker/php-fpm-env.conf` / `php.ini`): `memory_limit = 256M`, `max_execution_time = 360`, `pm = dynamic`, `pm.max_children = 15`.

### Etap 2 (P0): Naprawa protokołów dostawców AI (Gemini, OpenAI Responses, Anthropic, DeepSeek)
1. **Wspólny normalizator historii ról (`MessageRoleNormalizer`):**
   - Wydzielenie i zastosowanie scalania sąsiednich wiadomości tej samej roli (`user + user`, `assistant + assistant`) po `HistoryCompactor` oraz przy dokładaniu instrukcji syntezy dla **wszystkich** dostawców (`AnthropicProvider`, `GeminiProvider::reply` i `generateWithToolCalls`, `DeepSeekProvider`, `OpenRouterProvider`).
2. **Poprawki `OpenAiProvider` (Responses API):**
   - Zachowywanie elementów `reasoning` (z `include: ['reasoning.encrypted_content']` przy `store: false`) w metadanych `ToolCall` i odsyłanie ich w kolejnych iteracjach pętli narzędzi.
   - Rozpoznawanie `status === 'incomplete'` z powodem `max_output_tokens` (rzucanie `output_limit`, jeśli brak tekstu, lub zwrócenie częściowej odpowiedzi tekstowej wzorem `GeminiProvider`) oraz obsługa `part['type'] === 'refusal'`.
3. **Poprawki `GeminiProvider`:**
   - Zachowywanie wszystkich części `thought` i `thoughtSignature` z odpowiedzi modelu w metadanych tury narzędziowej, tak aby Gemini 2.5 / 3 otrzymywało kompletną sygnaturę myślenia w kolejnym kroku.
   - Bezpieczne mapowanie `finishReason` (`SAFETY`, `PROHIBITED_CONTENT`, `RECITATION` → czytelny kod `content_blocked`; `MALFORMED_FUNCTION_CALL` → przekazanie informacji zwrotnej do pętli samonaprawy).
   - Obsługa konfliktu *narzędzia + generowanie obrazów*: gdy użytkownik wybierze model `*-image*` w zakładce `/agents` lub poprosi model tekstowy o wygenerowanie obrazków, jasne poinformowanie modelu/użytkownika o trybie działania i zwiększenie bufora dla odpowiedzi wieloobrazkowych (lub limit 1 obrazu na odpowiedź w promptcie systemowym modeli `*-image*`).

### Etap 3 (P0/P1): Pętla samonaprawy narzędzi (`Self-Correction`) zamiast `HTTP 503`
1. **Łagodna walidacja i koercja bezpiecznych typów w [`ToolSchemaValidator.php`](file:///home/antigravity/virral-agents/src/Infrastructure/Tools/ToolSchemaValidator.php):**
   - Traktowanie `null` dla kluczy nieobecnych w `required` jako pominięcia opcjonalnego parametru (`unset($data[$key])`).
   - Bezpieczna koercja całkowitych stringów numerycznych (np. `"10"` → `10`) i bezstratnych floatów (`10.0` → `10`) dla pól `integer`.
2. **Zwrot błędu walidacji do modelu w [`AgentRunner.php`](file:///home/antigravity/virral-agents/src/Service/AgentRunner.php):**
   - Zamiast rzucać `AiConnectionException('invalid_response')` w `ToolCallParser` przy nieznanym narzędziu lub błędnych argumentach, przekazywanie do kolejnej iteracji `ToolResult(status: 'error', output: ['error' => 'invalid_tool_call', 'message' => '...'])` (z limitem maks. 2 błędów walidacji z rzędu), co pozwala modelowi natychmiast poprawić wywołanie bez utraty wcześniejszych wyników.

### Etap 4 (P1): Odporność `ProviderTransport`, cache katalogów modeli i czytelna diagnostyka
1. **Rozbudowa retry w [`ProviderTransport.php`](file:///home/antigravity/virral-agents/src/Infrastructure/AI/ProviderTransport.php):**
   - Dodanie retry z exponential backoff + losowy jitter oraz respektowaniem nagłówka `Retry-After` (do 5 s) dla kodów: `429`, `500`, `502`, `503`, `504` oraz `529` (Anthropic Overloaded), a także 1 ponowienia przy przejściowym `ConnectException` (DNS / TLS handshake reset).
2. **Odporność i cache TTL katalogu modeli (`var/cache/ai-models-*.json`):**
   - Zmiana zachowania `OpenAiProvider::listModels()` i `AnthropicProvider::listModels()` z rzucania wyjątku na `continue` przy nieznanych formatach ID modeli.
   - Wprowadzenie wspólnego pliku cache z TTL (np. 30 minut + fallback do `stale` przy błędzie sieci, na wzór `ZaiModelCatalogue`), dzięki czemu `ProviderRegistry::resolve()` przestanie wykonywać zewnętrzne `GET /models` przy każdej wiadomości czatu.
3. **Domknięcie diagnostyki `AiConnectionException` i słownika `AI_ERRORS`:**
   - Rozszerzenie konstruktora [`AiConnectionException`](file:///home/antigravity/virral-agents/src/Exception/AiConnectionException.php) o opcjonalne bezpieczne metadane diagnostyczne (`array $diagnostics = []` — wyłącznie zamknięte pola liczbowe/enum: `upstream_status`, `finish_reason`, `thoughts_tokens`, `output_tokens`, nigdy surowa treść od dostawcy!) i logowanie ich w `ChatService` / `middleware.php`.
   - Dodanie brakujących kodów `output_limit`, `content_blocked` i `provider_bad_request` do `AI_ERRORS` w [`chat-api.js`](file:///home/antigravity/virral-agents/public/ui/chat/chat-api.js).

### Etap 5 (P2): Przyspieszenie pętli agenta (równoległe narzędzia `Read`) oraz klienta IMAP / iCal
1. **Obsługa paczki wywołań narzędzi (`list<ToolCall>`) w jednej iteracji `AgentRunner`:**
   - Włączenie odbierania wszystkich `tool_calls` / `functionCall` / `tool_use` z pojedynczej odpowiedzi Gemini, OpenAI i Anthropic.
   - Automatyczne wykonanie wszystkich narzędzi `Read` w tej samej turze (z natychmiastowym podniesieniem flagi `tainted`, jeśli którekolwiek narzędzie zwraca dane niezaufane, oraz zatrzymaniem na karcie zgody `ASK`, jeśli w paczce pojawi się narzędzie `Write`/`ExternalRead`).
2. **Optymalizacja `ImapReadOnlyClient` i `CalendarListEventsTool`:**
   - Zastąpienie `UID SEARCH ALL` + N pojedynczych `UID FETCH` w [`ImapReadOnlyClient.php`](file:///home/antigravity/virral-agents/src/Infrastructure/Mail/ImapReadOnlyClient.php) jednym zbiorczym zapytaniem `FETCH` dla zakresu ostatnich wiadomości z `EXISTS` oraz ponowne użycie otwartego połączenia TLS w ramach jednego żądania PHP.
   - Krótki cache w pamięci/pliku (60–120 s) lub współbieżne pobieranie źródeł `.ics` z limitem rozmiaru strumienia w [`CalendarListEventsTool.php`](file:///home/antigravity/virral-agents/src/Infrastructure/Tools/CalendarListEventsTool.php).

---

## 4. Weryfikacja każdego etapu

Po zatwierdzeniu planu każdy etap będzie weryfikowany pełnym zestawem testów projektu:
- Testy jednostkowe i integracyjne PHPUnit (`composer test`) obejmujące nowe przypadki brzegowe dostawców, `AgentRunner`, `ToolSchemaValidator`, `ChatRepository` i `ImapReadOnlyClient`,
- Testy kontrolera i API frontendu (`composer test-ui`),
- Linter stylu kodu (`composer lint` / `composer check-all`).
