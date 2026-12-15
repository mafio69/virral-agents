# HANDOFF

## Jak prowadzić

- Pałeczka na **jedną** kolejną sesję. Na starcie sesji przeczytaj, na końcu **wyzeruj i napisz od nowa** — bez dopisywania pod spodem.
- Maksymalnie ~30 linii. Tylko to, czego następna sesja nie odczyta szybko z kodu, `STATUS.md` ani `git status`.
- Historia trafia do `CHANGELOG.md`, stan projektu do `STATUS.md`, trwałe mechanizmy do `REPO.md`.
- Bez sekretów, haseł, tokenów i ścieżek do nich.

---

## 2026-12-16 — Audyt napraw i optymalizacji AI (Etapy 1–5) gotowy i przetestowany lokalnie

- **Gałąź / stan:** `fix/ai-reliability-and-optimizations` (5 commitów powyżej `develop` / `1668396`, **jeszcze niewypchnięta** na `origin`).
- **Zrobione w tej sesji:**
  - Wdrożono wszystkie 5 etapów z `plan_napraw_i_optymalizacji_ai.md` (zadania DevBrain `#591`–`#595` oznaczone jako `done`):
    1. `1d1ff59` (Etap 1 P0): `@ignore_user_abort(true)`, kolumna `started_at` + wygaszanie blokad `running` (`420 s`), shutdown guard, `SQLite WAL`, tuning `php-fpm-env.conf`, auto-polling w `chat-controller.js`.
    2. `7d4d594` (Etap 2 P0): `MessageRoleNormalizer`, OpenAI `reasoning.encrypted_content` + `incomplete`/`refusal`, Gemini `thought`/`thoughtSignature` + `content_blocked`.
    3. `5a066fb` (Etap 3 P0/P1): koercja opcjonalnych `null` i int w `ToolSchemaValidator`, pętla `Self-Correction` (maks. 2 próby) w `AgentRunner`.
    4. `a7f3e69` (Etap 4 P1): retry transportu (backoff + jitter + `Retry-After`), usunięcie poison pill w `listModels()`, dyskowy cache modeli TTL 30 min, diagnostyka `AiConnectionException` i komunikaty UI.
    5. `3c6d0fd` (Etap 5 P2): równoległe paczki narzędzi `Read` w `AgentRunner` z ochroną `taint tracking` i limitem wyniku `24 KB`, zbiorczy `FETCH` + współdzielona sesja TLS w `ImapReadOnlyClient`, cache 90 s i limit 5 MB w `CalendarListEventsTool`.
  - Walidacja automatyczna zielona: `composer lint` `0/257`, `PHPUnit` `417/417` (`1943` asercje), `composer validate --strict` OK.
  - Test manualny E2E na `http://localhost:8585/agents` i `/chat` (Todoist + Kalendarz, Dziennik akcji, druga tura, zwykły czat): **0 błędów JS, 0 błędów HTTP 4xx/5xx, 0 akcji WRITE**.
- **Otwarte / następne kroki:**
  1. Pierwsze działanie: `./dev-start.sh` (`http://localhost:8585`); ewentualne `docker compose up -d --force-recreate app` dla załadowania nowych limitów `php-fpm-env.conf`.
  2. Zgoda Mariusza na `git push -u origin fix/ai-reliability-and-optimizations` (i ewentualny PR do `develop`) + opcjonalny wpis na Tablicę projektu DevBrain po podaniu linku projektu.
  3. Nowe wymaganie Mariusza do wdrożenia: **gdy użytkownik jest wylogowany, ma się pokazywać `landing page` z dużym, wyśrodkowanym przyciskiem „Zaloguj” na środku** (`public/ui/landing.html`, plus zachowanie `/agents` i `/chat` przy `401`).
- **Uwagi:**
  - Nie commitować nieśledzonych plików roboczych w `Design/141226/`.
