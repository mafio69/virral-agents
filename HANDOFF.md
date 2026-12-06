# HANDOFF

## Jak prowadzić

- Pałeczka na **jedną** kolejną sesję. Na starcie sesji przeczytaj, na końcu **wyzeruj i napisz od nowa** — bez dopisywania pod spodem.
- Maksymalnie ~30 linii. Tylko to, czego następna sesja nie odczyta szybko z kodu, `STATUS.md` ani `git status`.
- Historia trafia do `CHANGELOG.md`, stan projektu do `STATUS.md`, trwałe mechanizmy do `REPO.md`.
- Bez sekretów, haseł, tokenów i ścieżek do nich.

---

## 2026-12-06 — Etap 1 (`#69-547`): pierwszy pion agenta w czacie (`Todoist Read`)

- **Gałąź / stan:** `feat/agent-slice-1-todoist-read` (od lokalnego `develop` z włączonym `feat/agent-tools-plan`). Wszystkie zmiany gotowe i zweryfikowane; oczekują na zgodę Mariusza na lokalny `commit`, sprawdzenie na żywo w `/chat` oraz oznaczenie `#69-547` jako `done`.
- **Zrobione w tej sesji:**
  - `src/Dto/Agent/` (`ToolRisk`, `ToolContext`, `ToolCall`, `ToolResult`, `AgentModelReply`) + `src/Infrastructure/Tools/` (`AgentToolInterface`, `ToolSchemaValidator`, `ToolRegistry` z `forContext(tainted)`, `WebSearchTool`, `WebFetchTool`, `TodoistFindTasksTool`) oraz refaktor `src/Infrastructure/AI/WebTools.php` bez zmiany ASK.
  - Neutralny kontrakt `AgentToolClientInterface::generateWithToolCalls()` (+ `ToolCallParser`) we wszystkich 7 klientach AI (`Anthropic`, `OpenAI Responses`, `Gemini`, `DeepSeek`, `OpenRouter`, `OpenAiCompatClient`/Z.ai, `OvhAiClient`).
  - `AgentRunner` (pętla `Read` maks. 6 iteracji, dzienny budżet 150 000 tokenów przez `ChatUsageRepository::sumTokensToday()` + fallback ze znaków) wpięty w `ChatReplyGenerator` / `ChatService` / `dependencies.php` + konfiguracja `agent` w `config/app.php` i `TODOIST_API_KEY` w `settings.php` / `php-fpm-env.conf` / `docker-compose.yml`.
  - UI czatu: `public/ui/chat/chat-tools.js` (`Użyto narzędzia: todoist_find_tasks`) podpięty w `chat-app.js` i `chat.html` (`?v=20261206-agent-tools`).
  - Pełna walidacja: `composer lint` 0/218, `PHPUnit` 351/351 (1582 asercje), `composer validate --strict` OK, testy UI (`Node 24`) 127/127.
- **Od czego zacząć:**
  1. Zacommitować `feat/agent-slice-1-todoist-read`, wykonać test na żywo w `/chat` z `TODOIST_API_KEY` w `.env` („Jakie mam zadania na dziś w Todoist?”) i oznaczyć `#69-547` jako `done` w MCP `devbrain`.
  2. Wystartować **Etap 2 (`#69-548`, `feat/agent-slice-2-todoist-write-audit`)**: `todoist_add_task` (`Write`), wznawialne `waiting_approval` w SQLite, karta `Allow`/`Deny` w UI + *Dziennik akcji agenta*.
- **Pułapki:**
  - PHP/Composer uruchamiaj w rootless Dockerze z `APP_UID=0 APP_GID=0`; testy UI w `node:24-alpine` wymagają `bash`.
  - Po dopisaniu `TODOIST_API_KEY` do `.env` odtwórz kontener `app` (`docker compose up -d --force-recreate app`).
