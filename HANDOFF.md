# HANDOFF

## Jak prowadzić

- Pałeczka na **jedną** kolejną sesję. Na starcie sesji przeczytaj, na końcu **wyzeruj i napisz od nowa** — bez dopisywania pod spodem.
- Maksymalnie ~30 linii. Tylko to, czego następna sesja nie odczyta szybko z kodu, `STATUS.md` ani `git status`.
- Historia trafia do `CHANGELOG.md`, stan projektu do `STATUS.md`, trwałe mechanizmy do `REPO.md`.
- Bez sekretów, haseł, tokenów i ścieżek do nich.

---

## 2026-12-06 — Przekazanie do Neona: `docs/AGENT-PLAN.md` (5 przekrojów pionowych) + DT `#69`

- **Gałąź / stan:** `feat/agent-tools-plan` (zacommitowane lokalnie: `docs/AGENT-PLAN.md`, `HANDOFF.md`, `STATUS.md`, `CHANGELOG.md`; **2 lokalne commity do przodu względem `origin/feat/agent-tools-plan`, bez push i bez scalania do `develop`**).
- **Zrobione:**
  - Zatwierdzono `docs/AGENT-PLAN.md` z 5 decyzjami właściciela (Telegram `long-polling` bez portów, poczta tylko odczyt z blokadą `Write`/`Destructive`, osobne białe listy HA w `config/app.php` bez zamków/alarmów/bram/`shell_command`, limity `6` iteracji / `15` `Write`/dobę / `150 000` tokenów/dobę, brak zapamiętywania zgody) i przebudowano sekcję 6 na **5 przekrojów pionowych (vertical slices)** — każdy od UI/CLI po SQLite z twardym **Kryterium działania** (zero płaskich warstw!).
  - Założono w MCP DevBrain-Todo listę **`#69` (`virral-agents — Agent z narzędziami`)** i dodano wszystkie 5 etapów: **`#69-547`** (Etap 1 Todoist Read), **`#69-548`** (Etap 2 Todoist Write + ASK + Dziennik akcji), **`#69-549`** (Etap 3 CLI cron + Telegram), **`#69-550`** (Etap 4 Home Assistant), **`#69-551`** (Etap 5 Kalendarz/GitHub/Poczta Read + taint tracking). MCP `devbrain` jest już podpięty w Antigravity.
  - Zainstalowano `vendor/` i potwierdzono pełną walidację: `composer lint` 0/200, `PHPUnit` 335/335 (1522 asercje), `composer validate --strict` OK, testy UI 124/124.
  - Globalny skill `formularz-pytan` jest aktywny (przy `N≥2` pytaniach używaj widżetu `generative_ui` z `N-1` polami `textarea` + ostatnie pytanie w czacie).
- **Od czego zacząć (instrukcja dla Neona):**
  1. Poproś Mariusza o zgodę na lokalny merge `feat/agent-tools-plan` → `develop` (i opcjonalny `push` `develop`), żeby każdy nowy branch widział aktualny `docs/AGENT-PLAN.md`.
  2. Zarezerwuj zadanie **`#69-547`** w MCP `devbrain` (`devbrain_todo_note` z `[CLAIMED]`), załóż gałąź `feat/agent-slice-1-todoist-read` z `develop` i zrealizuj **Etap 1** jako pełny pion (UI chip + `ChatController`/`ChatService` + `AgentRunner` + neutralne `ToolCall`/`ToolResult` w dostawcach + `ToolRegistry`/`ToolSchemaValidator`/refaktor `WebTools` + `todoist_find_tasks` + testy + wykazanie działania w `/chat`).
- **Pułapki i komendy testowe:**
  - PHP/Composer uruchamiaj w rootless Dockerze z `0:0`: `APP_UID=0 APP_GID=0 docker compose run --rm --no-deps app sh -c "composer lint && composer test && composer validate --strict --no-check-publish"`.
  - Testy UI wymagają `bash` (dla `deploy-prod.test.mjs` i `dev-start.test.mjs`): `docker run --rm -v "$PWD:/work" -w /work node:24-alpine sh -c "apk add --no-cache bash >/dev/null && sh bin/test-ui.sh"`.
  - Przed każdym poleceniem Bash i użyciem sieci/MCP pytaj Mariusza o zgodę (`AGENTS.md`); nie commituj nieśledzonych plików roboczych (`agents.code-workspace`, `docs/INSTRUCTIONS.md`, `docs/INSTRUKCJA.md`, `docs/Makefile`, `favicon.svg`).
