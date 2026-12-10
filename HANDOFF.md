# HANDOFF

## Jak prowadzić

- Pałeczka na **jedną** kolejną sesję. Na starcie sesji przeczytaj, na końcu **wyzeruj i napisz od nowa** — bez dopisywania pod spodem.
- Maksymalnie ~30 linii. Tylko to, czego następna sesja nie odczyta szybko z kodu, `STATUS.md` ani `git status`.
- Historia trafia do `CHANGELOG.md`, stan projektu do `STATUS.md`, trwałe mechanizmy do `REPO.md`.
- Bez sekretów, haseł, tokenów i ścieżek do nich.

---

## 2026-12-06 — Przerwa w trakcie testu manualnego Etapu 1 (`#69-547`)

- **Gałąź / stan:** `feat/agent-slice-1-todoist-read` (zacommitowane lokalnie: Etap 1 `172f94a` + poprawki `bin/restoreDevPass.sh` i `bin/restore-dev-user.php` + handoff/status; **bez push i bez scalania**). Aplikacja dev działa lokalnie na `http://localhost:8585` (`./dev-start.sh`, `.env` z Latitude).
- **Zrobione w tej sesji:**
  - Pełny pion **Etapu 1 (`#69-547`)**: `ToolRisk`/`ToolRegistry`/`ToolSchemaValidator` + refaktor `WebTools` (bez zmiany ASK) + `TodoistFindTasksTool` + neutralny `AgentToolClientInterface::generateWithToolCalls()` u wszystkich 7 klientów AI + `AgentRunner` (limit 6 iteracji, dzienny budżet 150 000 tokenów w SQLite) + chip narzędzia w UI (`public/ui/chat/chat-tools.js`).
  - Naprawiono `bin/restoreDevPass.sh` (usunięto `sudo`, dodano wykrywanie rootless Docker `0:0` / rootful `1000:1000` z `-u`) oraz `bin/restore-dev-user.php` (usunięto przypadkowe ` ./` przed `<?php` w linii 1).
  - Pełna walidacja zielona: `composer lint` 0/218, `PHPUnit` 351/351 (1582 asercje), `composer validate --strict` OK, testy UI (`Node 24`) 127/127.
- **Otwarte — od czego zacząć po przerwie:**
  1. **Naprawić uprawnienia do `var/logs/` (znaleziona przyczyna zablokowanego `#send-button` na `http://localhost:8585/chat`!):** `GET /api/chats` zwraca `HTTP 200` z PHP Warningiem przed JSON-em: `Warning: file_put_contents(/var/www/var/logs/2026/12/2026-12-06.log): Failed to open stream: Permission denied` — co psuje parsowanie JSON i zostawia `state.authenticated = null` w UI. Naprawić właściciela/uprawnienia `var/logs/` pod rootless Docker (`APP_UID=0:0`) i sprawdzić `display_errors=Off` w PHP-FPM.
  2. Dokończyć test na żywo Etapu 1 w `/chat` (z `TODOIST_API_KEY` w `.env`: *„Jakie mam zadania na dziś w Todoist?”* → odpowiedź z zadaniami + chip `Użyto narzędzia: todoist_find_tasks`) i dopiero wtedy oznaczyć `#69-547` jako `done` w MCP `devbrain` (obecnie `[CLAIMED]`).
  3. Po odbiorze Etapu 1 — wystartować **Etap 2 (`#69-548`, `feat/agent-slice-2-todoist-write-audit`)**.
- **Stałe pozwolenia i pułapki:**
  - Mariusz potwierdził stałe pozwolenie na: pełne testy przed commitem, samodzielny lokalny `commit` po zielonych testach, uruchamianie `./dev-start.sh` oraz `docker compose logs`.
  - Rootless Docker: `APP_UID=0 APP_GID=0` przy `docker compose run`; testy UI w `node:24-alpine` wymagają `bash`.
