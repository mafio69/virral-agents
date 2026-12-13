# STATUS

## Jak prowadzić

- Stan **na teraz**: plik jest nadpisywany, nie dopisywany. Historia każdej zmiany trafia do `CHANGELOG.md`.
- Sekcje: Aktualnie, Gotowe, Otwarte/niepotwierdzone, Następny priorytet. Krótko, bez opisów przebiegu testów.
- Wyniki testów podawaj tylko ostatnie, z datą.
- Kolejka zadań: DevBrain-Todo, lista „virralAI” (id 62) oraz „virral-agents — Agent z narzędziami” (id 69).

---

**Ostatnia aktualizacja:** 2026-12-12
**Gałąź:** `develop` (lokalny commit z aktualizacją `AGENTS.md`, `README.md`, `STATUS.md`, `HANDOFF.md`; **bez push i bez scalania**).
**Stan 4 gałęzi przed tym commitem:** `origin/develop` = `40ee876`, `origin/master` = `9559230` (PR #37), lokalny `master` = `cc29a78` (46 commitów w tyle).
**Ostatnia walidacja (2026-12-12, kontener `app` PHP 8.4):** `composer lint` 0/251, `PHPUnit` 396/396 (1857 asercji), `composer validate --strict --no-check-publish` OK. Testy UI (`node:24-alpine`) do uruchomienia w kolejnej sesji.

## Gotowe (w develop)

- **Konto i role:** rejestracja z obowiązkowym potwierdzeniem e-maila, logowanie z limitem prób (`TRUSTED_PROXIES`), sesja HttpOnly + Bearer, reset zapomnianego hasła linkiem e-mail, role `admin`/`user` (`AdminOnlyMiddleware` zwraca 404 nie-adminowi).
- **Zarządzanie dostawcami AI (admin-only):** `GET/POST/PUT/DELETE /api/ai-providers`, `POST/DELETE /api/ai-models` z szyfrowaniem sekretów (`SecretService`).
- **Ochrona danych:** szyfrowanie pól (XChaCha20-Poly1305, `USER_DATA_KEY`), HMAC e-maili i IP, hashe tokenów, migracja CLI `bin/protect-user-data.php`.
- **Czat AI (`/chat`):** OVH, Z.ai (GLM), OpenAI, Anthropic, Gemini, OpenRouter, DeepSeek; retry chwilowych 502/503 w `ProviderTransport`; przycisk `+` (obrazy vision + pliki tekstowe do 12 KB); `HistoryCompactor` (8 ostatnich tur); ślady Langfuse (`LANGFUSE_ENABLED=true`).
- **Wyszukiwanie WWW (ASK) i wielozapytaniowy research:** MCP `web_search`, listy wyszukiwań (`pool`/jednorazowe), wielozapytaniowe wyszukiwanie z `approve-all` i auto-ładowaniem zapytań z promptu (`7498126`), przekazywanie szczegółów walidacji błędów do UI (`40ee876`), bezpieczny fetcher z przekierowaniami i ekstrakcją `main`/`article`.
- **Moi Agenci (`/agents`) i narzędzia agenta (Etapy 1–5):**
  - Izolowana zakładka `/agents` (dostawcy ograniczeni do Claude i Google), pasek zasobów z dziennym budżetem `200 000` tokenów, przyciskiem `+50 000` (`/api/agent/budget/add`) i szacunkowym dziennym kosztem USD, zwijane chipy uprawnień (`ResizeObserver`) oraz edytowalne zapisane prompty.
  - Rejestr narzędzi (`ToolRegistry`, `ToolSchemaValidator`, `AgentRunner`, `max_iterations = 6`, `daily_write_limit = 15`), szyfrowany *Dziennik akcji* (`/api/agent/audit`), karty zgody `Allow/Deny` (`/api/agent/approvals/{id}/decision`).
  - **Todoist:** `todoist_find_tasks` (`Read`) i `todoist_add_task` (`Write` + ASK).
  - **Telegram + CLI pod cron:** `bin/agent-run.php` z blokadą `flock` i zgodami `Allow/Deny` przez Telegram `long-polling`.
  - **Home Assistant:** `ha_get_state` (`Read`), `ha_call_service` (`Write`), białe listy przez `config/app.php` i env (`HA_READ_ENTITIES`, `HA_WRITE_SERVICES`, `HA_WRITE_ENTITIES`), ścisła allowlista scen z podglądem efektu, walidacja parametrów światła i twarde blokady domen krytycznych w PHP.
  - **Kalendarz iCal i poczta Gmail (tylko odczyt):** rozwijanie `RRULE`, walidacja iCal, klasyfikacja priorytetów poczty P1–P4 (etykiety `X-GM-LABELS`), techniczny `taint tracking` z tarczą w UI (po odczycie niezaufanych treści wycinane są narzędzia `Write`/`Destructive`).
  - **Pamięć długoterminowa agenta:** szyfrowana pamięć (`/api/agent/memory`) z narzędziem `Allow/Deny` i panelem w `/agents`.
- **Autodeploy (prod):** `.github/workflows/deploy.yml` + `ops/deploy-virral-agents` + `bin/deploy-prod.sh` (forced-command CI key po Tailscale + SSH).
- **Środowisko dev:** `./dev-start.sh` z obsługą `SEARCH_COMPOSE_FILE_DEV` / `COMPOSE_FILE_PATH`, `display_errors=off` w `docker/php-fpm-env.conf`, bindowanie Nginxa na `127.0.0.1` domyślnie.

## Otwarte / do dokończenia

- **Testy UI (`node:24-alpine`):** uruchomić `docker run --rm -v "$PWD:/app" -w /app node:24-alpine sh bin/test-ui.sh` (przerwane przez zamknięcie sesji).
- **Pełna aktualizacja `REPO.md` i `CHANGELOG.md`:** dopisać mechanizmy z 2026-12-07–2026-12-11 (architektura `/agents`, narzędzia, pamięć, budżet, taint tracking, multi-query web search).
- **Wyrównanie 4 gałęzi (2× `master` + 2× `develop`):** po zielonych testach i pełnej dokumentacji → `push origin develop` → PR `develop` → `master` → po scaleniu PR wyrównać `master`, `origin/master`, `develop`, `origin/develop` na ten sam `commit`.
- **Zaległe drobiazgi z kodu:** naprawa `TaskController` (`int $id` → `(int)$request->getAttribute('id')`), ewentualne pozostałe punkty z `TODO-zrodla.md` (E2.3–E2.5, E3.2–E3.4), Faza 3 i Faza 4 dostawców AI w UI.

## Następny priorytet

1. Uruchomić `./dev-start.sh` i testy UI w `node:24-alpine`.
2. Dokończyć aktualizację `REPO.md` i `CHANGELOG.md`.
3. Wyrównać wszystkie 4 gałęzie (`master`, `origin/master`, `develop`, `origin/develop`) na jeden `commit` przez PR `develop` → `master` (za zgodą Mariusza na `push`/PR).
4. Dopiero po wyrównaniu gałęzi przejść do kolejnych zadań rozwojowych.
