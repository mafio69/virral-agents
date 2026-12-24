# STATUS

## Jak prowadzić

- Stan **na teraz**: plik jest nadpisywany, nie dopisywany. Historia każdej zmiany trafia do `CHANGELOG.md`.
- Sekcje: Aktualnie, Gotowe, Otwarte/niepotwierdzone, Następny priorytet. Krótko, bez opisów przebiegu testów.
- Wyniki testów podawaj tylko ostatnie, z datą.
- Kolejka zadań: DevBrain-Todo, lista „virralAI” (id 62) oraz „virral-agents — Agent z narzędziami” (id 69).

---

**Ostatnia aktualizacja:** 2026-12-23
**Gałąź:** develop (scalone lokalnie fix/ai-reliability-and-optimizations; wypchnięte wyłącznie origin/develop).
**Ostatnia walidacja (2026-12-23):** composer lint 0/257, PHPUnit 417/417 (1943 asercje), composer validate --strict --no-check-publish OK.

## Gotowe (w develop)

- **Konto i role:** rejestracja z obowiązkowym potwierdzeniem e-maila, logowanie z limitem prób (`TRUSTED_PROXIES`), sesja HttpOnly + Bearer, reset zapomnianego hasła linkiem e-mail, role `admin`/`user` (`AdminOnlyMiddleware` zwraca 404 nie-adminowi).
- **Zarządzanie dostawcami AI (admin-only):** `GET/POST/PUT/DELETE /api/ai-providers`, `POST/DELETE /api/ai-models` z szyfrowaniem sekretów (`SecretService`).
- **Ochrona danych:** szyfrowanie pól (XChaCha20-Poly1305, `USER_DATA_KEY`), HMAC e-maili i IP, hashe tokenów, migracja CLI `bin/protect-user-data.php`.
- **Czat AI (`/chat`):** OVH, Z.ai (GLM), OpenAI, Anthropic, Gemini, OpenRouter, DeepSeek; retry chwilowych 502/503 w `ProviderTransport`; przycisk `+` (obrazy vision + pliki tekstowe do 12 KB); `HistoryCompactor` (8 ostatnich tur); ślady Langfuse (`LANGFUSE_ENABLED=true`).
- **Wyszukiwanie WWW (ASK) i wielozapytaniowy research:** MCP `web_search`, listy wyszukiwań (`pool`/jednorazowe), wielozapytaniowe wyszukiwanie z `approve-all` i auto-ładowaniem zapytań z promptu (`7498126`), przekazywanie szczegółów walidacji błędów do UI (`40ee876`), bezpieczny fetcher z przekierowaniami i ekstrakcją `main`/`article`.
- **Moi Agenci (`/agents`) i narzędzia agenta (Etapy 1–5):**
  - Izolowana zakładka `/agents` (dostawcy: Anthropic Claude, Google Gemini, OpenAI ChatGPT), domyślnie włączone `AI może prosić o WWW (ASK)` działające **równolegle** ze wszystkimi narzędziami agenta (`allowWebAsk` w `AgentRunner` → `ResearchService::propose`), auto-research po 1. zgodzie (`AgentRunner::runResearchLoop`, maks. 7 dodatkowych WWW + synteza, twarde `tainted = true`), powiększone pola promptu (+50%) i limit zapisanych promptów `8000` znaków, pasek zasobów z dziennym budżetem `200 000` tokenów, przyciskiem `+50 000` (`/api/agent/budget/add`) i szacunkowym dziennym kosztem USD, zwijane chipy uprawnień (`ResizeObserver`) oraz edytowalne zapisane prompty.
  - Rejestr narzędzi (`ToolRegistry`, `ToolSchemaValidator`, `AgentRunner`, `max_iterations = 6`, `daily_write_limit = 15`), szyfrowany *Dziennik akcji* (`/api/agent/audit`), karty zgody `Allow/Deny` (`/api/agent/approvals/{id}/decision`).
  - **Todoist:** `todoist_find_tasks` (`Read`) i `todoist_add_task` (`Write` + ASK).
  - **Telegram + CLI pod cron:** `bin/agent-run.php` z blokadą `flock` i zgodami `Allow/Deny` przez Telegram `long-polling`.
  - **Home Assistant:** `ha_get_state` (`Read`), `ha_call_service` (`Write`), białe listy przez `config/app.php` i env (`HA_READ_ENTITIES`, `HA_WRITE_SERVICES`, `HA_WRITE_ENTITIES`), ścisła allowlista scen z podglądem efektu, walidacja parametrów światła i twarde blokady domen krytycznych w PHP.
  - **Kalendarz iCal i poczta Gmail (tylko odczyt):** rozwijanie `RRULE`, walidacja iCal, klasyfikacja priorytetów poczty P1–P4 (etykiety `X-GM-LABELS`), techniczny `taint tracking` z tarczą w UI (po odczycie niezaufanych treści wycinane są narzędzia `Write`/`Destructive`).
  - **Pamięć długoterminowa agenta:** szyfrowana pamięć (`/api/agent/memory`) z narzędziem `Allow/Deny` i panelem w `/agents`.
- **Autodeploy (prod):** `.github/workflows/deploy.yml` + `ops/deploy-virral-agents` + `bin/deploy-prod.sh` (forced-command CI key po Tailscale + SSH).
- **Środowisko dev:** `./dev-start.sh` z obsługą `SEARCH_COMPOSE_FILE_DEV` / `COMPOSE_FILE_PATH`, `display_errors=off` w `docker/php-fpm-env.conf`, bindowanie Nginxa na `127.0.0.1` domyślnie.
- **Audyt niezawodności AI (Etapy 1–5) i wylogowany Landing Page:** wdrożono odporność połączeń (`@ignore_user_abort`, wygaszanie blokad `420 s`, `SQLite WAL`, auto-polling), normalizację ról i zachowanie `reasoning`/`thoughtSignature`, koercję schematów + `Self-Correction`, retry z cache modeli TTL 30 min, równoległe narzędzia `Read` z limitem `24 KB` oraz wylogowany `landing page` z dużym przyciskiem `Zaloguj` na środku i przekierowaniem `401` (`/?next=...`).

## Otwarte / do dokończenia

- **Wyrównanie 4 gałęzi (2× `master` + 2× `develop`):** PR `develop` → `master` + autodeploy na produkcję + `fast-forward` `master`, `develop` i `origin/develop` na ten sam `commit`.
- **Zaległe drobiazgi z kodu:** naprawa `TaskController` (`int $id` → `(int)$request->getAttribute('id')`), ewentualne pozostałe punkty z `TODO-zrodla.md` (E2.3–E2.5, E3.2–E3.4), Faza 3 i Faza 4 dostawców AI w UI.

## Następny priorytet

1. Domknąć PR `develop` → `master` (wdrożenie poprawki FIRE na produkcję) i wyrównać wszystkie 4 gałęzie (`master`, `origin/master`, `develop`, `origin/develop`) na ten sam `commit`.
2. Przejść do kolejnych zadań rozwojowych po wyrównaniu gałęzi.
