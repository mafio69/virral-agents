# HANDOFF

## Jak prowadzić

- Pałeczka na **jedną** kolejną sesję. Na starcie sesji przeczytaj, na końcu **wyzeruj i napisz od nowa** — bez dopisywania pod spodem.
- Maksymalnie ~30 linii. Tylko to, czego następna sesja nie odczyta szybko z kodu, `STATUS.md` ani `git status`.
- Historia trafia do `CHANGELOG.md`, stan projektu do `STATUS.md`, trwałe mechanizmy do `REPO.md`.
- Bez sekretów, haseł, tokenów i ścieżek do nich.

---

## 2026-12-05 — Zatwierdzenie `docs/AGENT-PLAN.md` + pełna walidacja środowiska

- **Gałąź / stan:** `feat/agent-tools-plan` (zacommitowane lokalnie: `docs/AGENT-PLAN.md`, `HANDOFF.md`, `STATUS.md`, `CHANGELOG.md`; **bez push i bez scalania**).
- **Zrobione w tej sesji:**
  - Zweryfikowano `docs/AGENT-PLAN.md` względem kodu (`src/Infrastructure/AI/`), wpisano wszystkie 5 zatwierdzonych decyzji właściciela (Telegram long-polling bez portów, poczta tylko odczyt z taint trackingiem, osobne białe listy HA w `config/app.php` bez zamków/alarmów/bram/`shell_command`, limity `6` iteracji / `15` `Write`/dobę / `150 000` tokenów/dobę, brak zapamiętywania zgody) oraz poprawki architektoniczne (7 klientów już na `WebToolClientInterface`, `ToolRisk::ExternalRead`, neutralne DTO `ToolCall`/`ToolResult`, wznawialna maszyna stanów SQLite, własny walidator JSON Schema).
  - Zainstalowano `vendor/` (91 paczek z `composer.lock`) przez rootless Docker (`APP_UID=0 APP_GID=0`) i potwierdzono 100% zieloną walidację: `composer lint` 0/200, `PHPUnit` 335/335 (1522 asercje), `composer validate --strict` OK, testy UI (`Node 24`) 124/124.
  - Poza repo (globalnie w konfiguracji Antigravity): utworzono skill `formularz-pytan` (przy `N≥2` pytaniach `N-1` pól `textarea` w widżecie `generative_ui` + ostatnie pytanie w czacie).
- **Niezrobione / otwarte:**
  - `feat/agent-tools-plan` nie jest jeszcze wypchnięta (`push`) ani scalona do `develop`.
  - Kod w `src/` nietknięty — zadanie 1 z `docs/AGENT-PLAN.md` (`ToolRisk`, `AgentToolInterface`, walidator JSON Schema, `ToolRegistry`, refaktor `WebTools`) gotowe do startu.
  - Zdalny MCP DevBrain (`devbrain_todo_*`) nie był jeszcze podpięty w Antigravity (w rozmowie przekazano lokalny skrypt do dodania listy `virral-agents` w DT).
- **Od czego zacząć:**
  1. Uzgodnić z Mariuszem `push` / scalenie `feat/agent-tools-plan` do `develop`.
  2. Wystartować zadanie 1 z `docs/AGENT-PLAN.md` (nowy branch z `origin/develop`) albo domknąć otwarte punkty z `STATUS.md` (naprawa `TaskController` `int $id`, Faza 4/3 dostawców, testy manualne `v1.0.0`).
- **Pułapki:**
  - Rootless Docker: przy `docker compose run` używaj `APP_UID=0 APP_GID=0` (bez tego brak praw zapisu do `vendor/` i `dubious ownership`).
  - Kontener `app` ma PHP 8.4 + Composer, ale brak `node`; na hoście PHP 8.5.4 nie ma jeszcze `php8.5-xml` i `php8.5-sqlite3`, a w nieinteraktywnym bashu brak `node` w `PATH` — testy UI w kontenerze `node:24-alpine` wymagają `bash` (dla `deploy-prod.test.mjs` i `dev-start.test.mjs`).
  - Przed oceną gałęzi zawsze `git fetch --prune`; nie commitować nieśledzonych plików roboczych (`agents.code-workspace`, `docs/INSTRUCTIONS.md`, `docs/INSTRUKCJA.md`, `docs/Makefile`, `favicon.svg`).
