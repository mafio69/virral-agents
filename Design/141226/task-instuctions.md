Pracujesz w repo mafio69/virral-agents.
Najpierw przeczytaj AGENTS.md i zastosuj się do niego.

CEL
Wdróż redesign UI w stylu Landing Page
(public/ui/landing.html) na ekrany czatu i agentów.
Lekko, typograficznie: biel, cienkie linie,
zero metalicznych przycisków, ciężkich ramek i cieni.
Na telefonie (~390px) treść rozmowy ma zajmować
co najmniej 70% wysokości ekranu.

ŹRÓDŁO PRAWDY: TOKENY
Dodaj plik public/ui/virral-tokens.css (załączony).
Wszystkie kolory, odstępy, kreski i fonty bierz
z jego zmiennych. Nie wpisuj kolorów hex w CSS
ekranów. Brakuje tokenu? Zatrzymaj się i zapytaj,
nie wymyślaj wartości.

Najważniejsze reguły z design systemu:
- Tryb ustawia <body data-mode="chat|agents|lore">.
  Czat #fdfcfb, Moi Agenci #f9efec, Lore #f5ecdf
  (przez zmienne, nie wpisane na sztywno).
- Akcent = kolor tekstu. Turkus tylko w logo.
- Aktywny stan (zakładka trybu, wybrana opcja)
  = wyłącznie podkreślenie: border-bottom
  var(--underline-width) w var(--accent).
  Bez wypełnienia, bez ramki.
- Przycisk = podkreślony tekst, bez tła,
  text-underline-offset: var(--underline-offset).
  Hover: kolor var(--muted). Disabled: opacity .5.
- Focus-visible: outline var(--focus-width)
  solid var(--text), offset var(--focus-offset).
- Pole wpisu: bez ramki, tylko dolna linia
  var(--hairline) var(--line); w focus var(--accent).
- Ikony: kreska 1.8, rozmiar var(--icon-size),
  currentColor.
- Ciemne tło nadal przez body[data-theme="dark"].

ZAKRES, W TEJ KOLEJNOŚCI (jeden etap = jeden commit)
1. Widok rozmowy (public/ui/chat.html):
   - górna belka w 1 wierszu; pasek zasobów
     (tokeny, koszt USD, limity, uprawnienia)
     zwinięty pod małym wskaźnikiem z boku,
   - bursztynowy baner "Tryb tylko do odczytu"
     zastąp małą ikoną z dymkiem po kliknięciu:
     "Tryb tylko do odczytu — wczytano zewnętrzną
     treść, akcje zapisu są odcięte",
   - pomoc Markdown: mała ikona "h" w kółku
     przy polu wpisu, otwiera lekki dymek,
   - akcje (Pamięć, + Dodaj prompt, Dziennik akcji,
     WWW / Szukaj, Źródła) w JEDNYM wierszu
     linków/ikon, na mobile przewijanym poziomo
     albo w menu "…",
   - usuń "Model: …" nad polem i podpowiedź
     "Enter — wyślij" na mobile,
   - pole wpisu rośnie przy pisaniu (do 8000
     znaków), w spoczynku niskie.
2. Przełącznik trybów Czat / Moi Agenci / Lore
   z podkreśleniem aktywnego. Lore jeszcze nie
   istnieje: dodaj tylko pozycję w nawigacji
   i data-mode, bez logiki backendu.
3. Ekran agentów (public/ui/agents.html)
   w tym samym stylu.
4. Karta zgody Allow / Deny (tryb ASK) w nowym
   stylu.
5. Panele: Zapisane prompty, Pamięć, Dziennik
   akcji, Źródła WWW: jeden wspólny wzorzec.

TWARDE OGRANICZENIA
- Czysty HTML + CSS + natywne moduły ES.
  Bez bundlera, bez bibliotek UI, bez frameworków.
- Żadna funkcja nie może zniknąć: wybór dostawcy
  i modelu, lista rozmów, pasek zasobów,
  załączniki "+", wyszukiwanie WWW, Pamięć,
  Prompty, Dziennik akcji.
- Zmiany chirurgiczne: nie refaktoruj JS,
  który działa. Zmieniaj markup i CSS; JS tylko
  tam, gdzie wymaga tego nowe zachowanie
  (dymki, zwijany pasek, menu "…").
- Nie usuwaj public/ui/theme.css bez pytania.
  Martwy kod zgłoś, nie kasuj.
- Kontrast min. WCAG AA. Znany problem: var(--line)
  ma tylko 1.6:1 do tła; nie poprawiaj go sam,
  tylko zgłoś.

WERYFIKACJA KAŻDEGO ETAPU
- Uruchom istniejące testy (phpunit oraz
  tests/browser, jeśli dotyczą zmienionego
  ekranu): mają przechodzić jak przed zmianą.
- Zrzut ekranu: mobile 390x844 i desktop
  1440x900, w trybie jasnym i ciemnym.
  Na mobile zmierz wysokość obszaru rozmowy
  z długą odpowiedzią AI i podaj procent ekranu.
- Sprawdź z klawiatury: Tab przechodzi przez
  wszystkie akcje, focus jest widoczny.

NA KONIEC ETAPU ZGŁOŚ
Co zmieniłeś (pliki), wynik testów, procent
wysokości na mobile, zrzuty, oraz listę rzeczy,
których nie byłeś pewien. Nie zgaduj: jeśli coś
w tym opisie jest sprzeczne z kodem, zapytaj.