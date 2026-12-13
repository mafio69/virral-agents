# HANDOFF

## Jak prowadzić

- Pałeczka na **jedną** kolejną sesję. Na starcie sesji przeczytaj, na końcu **wyzeruj i napisz od nowa** — bez dopisywania pod spodem.
- Maksymalnie ~30 linii. Tylko to, czego następna sesja nie odczyta szybko z kodu, `STATUS.md` ani `git status`.
- Historia trafia do `CHANGELOG.md`, stan projektu do `STATUS.md`, trwałe mechanizmy do `REPO.md`.
- Bez sekretów, haseł, tokenów i ścieżek do nich.

---

## 2026-12-13 — Poprawka FIRE (`/agents` + WWW ASK), pełna dokumentacja i wyrównanie gałęzi

- **Zrobione w tej sesji:**
  - Naprawiono regres FIRE w `/agents`: checkbox `#research-mode` (`AI może prosić o WWW (ASK)`) jest domyślnie zaznaczony w `public/ui/agents.html`, a `ChatService` + `ChatReplyGenerator` + `AgentRunner` udostępniają w trybie agenta **jednocześnie** narzędzia agenta (Todoist, Kalendarz, Gmail, HA, Pamięć) oraz `web_search`/`web_fetch` (`ExternalRead` → karta zgody `Allow`/`Deny` przez `ResearchService::propose`).
  - Zaktualizowano komplet dokumentacji: `AGENTS.md`, `README.md`, `REPO.md`, `CHANGELOG.md`, `STATUS.md`, `HANDOFF.md`.
  - Pełna walidacja zielona: `composer lint` 0/251, `PHPUnit` 398/398 (1867 asercji), `composer validate --strict --no-check-publish` OK, testy UI (`node:24-alpine` + `bash`) 141/141.
- **Stan gałęzi i wdrożenia:**
  - Poprawka wypchnięta na `origin/develop` i skierowana przez PR `develop` → `master` (autodeploy na produkcję po zielonym CI) wraz z wyrównaniem wszystkich 4 gałęzi (`master`, `origin/master`, `develop`, `origin/develop`) na ten sam `commit`.
- **Stałe pozwolenia / środowisko:**
  - Pierwsze działanie na repo: `./dev-start.sh` (`http://localhost:8585`).
  - `git fetch`, `git pull`, `git log`, `git diff` — bez pytania (`AGENTS.md`).
  - Testy PHP w kontenerze `app` (`docker compose exec -T app ...`), testy UI w `node:24-alpine` z `bash`.
