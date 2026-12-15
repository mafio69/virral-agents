# HANDOFF

## Jak prowadzić

- Pałeczka na **jedną** kolejną sesję. Na starcie sesji przeczytaj, na końcu **wyzeruj i napisz od nowa** — bez dopisywania pod spodem.
- Maksymalnie ~30 linii. Tylko to, czego następna sesja nie odczyta szybko z kodu, `STATUS.md` ani `git status`.
- Historia trafia do `CHANGELOG.md`, stan projektu do `STATUS.md`, trwałe mechanizmy do `REPO.md`.
- Bez sekretów, haseł, tokenów i ścieżek do nich.

---

## 2026-12-15 — Redesign UI (styl Landing Page) i naprawa budżetu tokenów scalone i wypchnięte na `develop`

- **Gałąź / stan:** `develop` == `origin/develop` (wypchnięto **wyłącznie `develop`** zgodnie z poleceniem Mariusza).
- **Zrobione w tej sesji:**
  - Wdrożono 5 etapów redesignu UI z `Design/141226`: `public/ui/virral-tokens.css` (3 odcienie bieli `Czat` / `Moi Agenci` / `Lore` + `Ciemne tło`), lekkie `chat.html` i `agents.html` (1-wierszowy header, zwinięte zasoby pod ikoną z boku, ikona tarczy z dymkiem zamiast bursztynowego banera, ikona `h` w kółku pomocy Markdown, ~85% ekranu mobile na czytanie), karty zgody `Allow`/`Deny` i wspólny wzorzec paneli w `chat-research.css`.
  - Naprawiono budżet tokenów w `AgentRunner`: bramka wyłącznie przed startem (min. rezerwa `10 000` tokenów); przekroczenie limitu w trakcie przebiegu nie wyrzuca pracy błędem, tylko wymusza turę syntezy końcowej z zebranych danych.
  - Pełna walidacja zielona: `composer lint` 0/251, `PHPUnit` 401/401 (1880 asercji), `composer validate --strict` OK, testy UI 143/143.
- **Otwarte / następne kroki:**
  1. Pierwsze działanie: `./dev-start.sh` (`http://localhost:8585`).
  2. Odbiór wizualny nowego UI na mobile i desktopie (jasny + ciemny) oraz ewentualny PR `develop` → `master` po zgodzie Mariusza.
  3. Opcjonalnie: budowa backendu 3. trybu `Lore` (maksymalnie prywatny czat) i dopisanie przycisku „Dodaj +50 tys. i wyślij” przy komunikacie braku budżetu na starcie.
- **Uwagi:**
  - `public/ui/theme.css` celowo nieusunięty (nadal używany przez `landing.html`).
  - `Design/141226/` to wzór graficzny — nie edytować istniejących plików i nie mieszać w commity kodu.
