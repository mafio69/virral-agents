# HANDOFF

## Jak prowadzić

- Pałeczka na **jedną** kolejną sesję. Na starcie sesji przeczytaj, na końcu **wyzeruj i napisz od nowa** — bez dopisywania pod spodem.
- Maksymalnie ~30 linii. Tylko to, czego następna sesja nie odczyta szybko z kodu, `STATUS.md` ani `git status`.
- Historia trafia do `CHANGELOG.md`, stan projektu do `STATUS.md`, trwałe mechanizmy do `REPO.md`.
- Bez sekretów, haseł, tokenów i ścieżek do nich.

---

## 2026-12-12 — Przerwa (Płomyk) przed wyrównaniem 2× `master` i 2× `develop`

- **Gałąź / stan:** `develop` (zaktualizowane `AGENTS.md`, `README.md`, `STATUS.md`, `HANDOFF.md` zacommitowane lokalnie; **bez push i bez scalania**).
- **Zrobione w tej sesji:**
  - Uruchomiono środowisko lokalne dev przez `./dev-start.sh` (`http://localhost:8585`).
  - Zapisano nowe stałe zasady w `AGENTS.md`: (1) start lokalnego środowiska dev jako pierwsze działanie na repozytorium, (2) brak pytania o zgodę na `git fetch`, `git pull`, `git log`, `git diff`.
  - Sprawdzono stan gałęzi po `git fetch origin`: `develop` / `origin/develop` było na `40ee876` (2 commity ponad PR #37: `7498126`, `40ee876`), `origin/master` na `9559230` (PR #37), lokalny `master` na `cc29a78` (46 commitów w tyle).
  - Przeszła walidacja PHP w kontenerze `app` (PHP 8.4): `composer lint` 0/251, `PHPUnit` **396/396 (1857 asercji)**, `composer validate --strict --no-check-publish` OK.
  - Zaktualizowano `README.md`, `STATUS.md` i `HANDOFF.md` pod bieżący stan aplikacji (zakładka `/agents`, narzędzia agenta, multi-query web search).
- **Nie zrobione — od czego zacząć w kolejnej sesji:**
  1. Uruchomić `./dev-start.sh` (pierwsze działanie na repo wg `AGENTS.md`).
  2. Dokończyć testy UI w kontenerze: `docker run --rm -v "$PWD:/app" -w /app node:24-alpine sh bin/test-ui.sh` (na hoście brak `node`, a PHP 8.5 na hoście nie ma `dom`/`xmlwriter`).
  3. Uzupełnić pełną aktualizację `REPO.md` (jak działają mechanizmy `/agents`, narzędzia, taint tracking, pamięć, budżet, multi-query search) i `CHANGELOG.md` (historia commitów z 2026-12-07–2026-12-11).
  4. Zacommitować zmiany na `develop`, po zgodzie Mariusza zrobić `git push origin develop`, otworzyć PR `develop` → `master` (uwaga: merge do `master` po zielonym CI odpala autodeploy) i wyrównać wszystkie 4 gałęzie (`master`, `origin/master`, `develop`, `origin/develop`) na dokładnie ten sam `commit`.
- **Stałe pozwolenia / środowisko:**
  - `git fetch`, `git pull`, `git log`, `git diff` — bez pytania (`AGENTS.md`).
  - Testy PHP uruchamiać w kontenerze `app` (`docker compose exec -T app ...`), testy UI w `node:24-alpine`.
