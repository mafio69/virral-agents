# HANDOFF

## Jak prowadzić

- Pałeczka na **jedną** kolejną sesję. Na starcie sesji przeczytaj, na końcu **wyzeruj i napisz od nowa** — bez dopisywania pod spodem.
- Maksymalnie ~30 linii. Tylko to, czego następna sesja nie odczyta szybko z kodu, `STATUS.md` ani `git status`.
- Historia trafia do `CHANGELOG.md`, stan projektu do `STATUS.md`, trwałe mechanizmy do `REPO.md`.
- Bez sekretów, haseł, tokenów i ścieżek do nich.

---

## 2026-12-23 — Domknięcie audytu AI (Etapy 1–5), Landing Page i scalenie do `develop`

- **Gałąź / stan:** `develop` po lokalnym scaleniu `fix/ai-reliability-and-optimizations`; na `origin` wypchnięto **wyłącznie `origin/develop`** (gałąź robocza pozostała lokalna).
- **Zrobione:** wdrożono Etapy 1–5 audytu niezawodności AI (`#591`–`#595`), nowy wylogowany `landing page` z dużym przyciskiem `Zaloguj` na środku i przekierowaniem `401` z `/chat` i `/agents`, porządki w `docs/Rozwój/` oraz pełną aktualizację dokumentacji.
- **Walidacja na `develop`:** `composer lint` 0/257, `PHPUnit` 417/417 (1943 asercje), `composer validate --strict --no-check-publish` OK.
- **Następne kroki:**
  1. Pierwsze działanie: `./dev-start.sh` (`http://localhost:8585`); przy zmianie `php-fpm-env.conf` odśwież kontener przez `docker compose up -d --force-recreate app`.
  2. Wyrównanie `develop` → `master` (PR + autodeploy na produkcję) oraz decyzja co do nieśledzonych materiałów w `Design/141226/` i `docs/DEVBRAIN-ux-poprawki-dashboard-projekty.md`.
