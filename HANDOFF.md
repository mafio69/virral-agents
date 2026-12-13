# HANDOFF

## Jak prowadzić

- Pałeczka na **jedną** kolejną sesję. Na starcie sesji przeczytaj, na końcu **wyzeruj i napisz od nowa** — bez dopisywania pod spodem.
- Maksymalnie ~30 linii. Tylko to, czego następna sesja nie odczyta szybko z kodu, `STATUS.md` ani `git status`.
- Historia trafia do `CHANGELOG.md`, stan projektu do `STATUS.md`, trwałe mechanizmy do `REPO.md`.
- Bez sekretów, haseł, tokenów i ścieżek do nich.

---

## 2026-12-13 — Zakończenie sesji (Płomyk): `/agents` auto-research + OpenAI wypchnięte na `develop`

- **Gałąź / stan:** `develop` (4 commity `a56e358..21a34c1` wypchnięte na `origin/develop` + lokalny commit handoffu na `develop` **bez push i bez scalania**). `master` i `origin/master` stoją na `2c8ecd4` (PR #38 scalony wcześniej dziś z poprawką FIRE).
- **Zrobione w tej sesji:**
  - **FIRE (już na `master` @ `2c8ecd4`):** w `/agents` checkbox `#research-mode` domyślnie zaznaczony, a `AgentRunner` udostępnia jednocześnie narzędzia agenta i `web_search`/`web_fetch` (ASK). Wyrównano wcześniej 4 gałęzie na `2c8ecd4` i zaktualizowano komplet dokumentacji (`AGENTS.md`, `README.md`, `REPO.md`, `CHANGELOG.md`, `STATUS.md`, `HANDOFF.md`).
  - **Nowe zmiany na `origin/develop` (`a56e358..21a34c1`):**
    1. Prasówka: 5 zapytań `site:` (Polska + BBC/CNN/Fox/ABC) + auto-load zapytań z przycisków sugestii.
    2. Naprawa `onSend` w Zapisanych promptach (`sendDraft()` zamiast `controller.send()`).
    3. Auto-research po 1. zgodzie w `/agents` (`AgentRunner::runResearchLoop`, `research_max_iterations = 8`: maks. 7 dodatkowych WWW + synteza, twarde `tainted = true`, zero `Write`/`Destructive`, SSRF-safe `PublicWebPageFetcher`), większe pola promptu (+50%) i limit zapisanych promptów `8000` znaków.
    4. Dopuszczenie `openai` (ChatGPT) obok `anthropic` i `google` w `/agents`.
  - **Walidacja (100% zielona):** `composer lint` 0/251, `PHPUnit` (PHP 8.4) 399/399 (1874 asercje), `composer validate --strict` OK, testy UI (`node:24-alpine` + `bash`) 143/143.
- **Następne kroki w kolejnej sesji:**
  1. Pierwsze działanie: uruchomić `./dev-start.sh` (`http://localhost:8585`).
  2. Test manualny na żywo w `/agents` długiego promptu redakcyjnego (auto-research 1+7 WWW, OpenAI/Anthropic/Google).
  3. Po odbiorze i zgodzie Mariusza: `git push origin develop`, PR `develop` → `master` (autodeploy na produkcję) i wyrównanie 4 gałęzi (`master`, `origin/master`, `develop`, `origin/develop`) na ten sam `commit`.
- **Stałe zasady / środowisko:**
  - `AGENTS.md`: start dev jako 1. działanie; `git fetch`, `git pull`, `git log`, `git diff` bez pytania.
  - Testy PHP w kontenerze `app` (`docker compose exec -T app ...`), testy UI w `node:24-alpine` z `bash`.
