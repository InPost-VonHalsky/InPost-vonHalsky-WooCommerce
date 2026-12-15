# Wtyczka InPost dla WooCommerce - instrukcja użytkownika

> 🇬🇧 English version: [../en/user-guide.md](../en/user-guide.md)

Wersja wtyczki 1.0.1 · WordPress 6.5+ · WooCommerce 8.0–11.1 · PHP 8.1+

> **Jak korzystać z tej instrukcji.** Instrukcja ma trzy części:
>
> 1. **[Szybki start](#szybki-start--10-kroków)** — 10 kroków od instalacji do pierwszej opublikowanej oferty i pierwszego zamówienia. Każdy krok kończy się punktem kontrolnym **„✅ Sukces, gdy…”**. Zacznij tutaj.
> 2. **[Dokumentacja szczegółowa](#dokumentacja-szczegółowa)** — opis każdego ekranu i ustawienia. Linki **„Więcej”** w Szybkim starcie prowadzą do właściwego miejsca.
> 3. **[Funkcje zaawansowane](#funkcje-zaawansowane)** — uzupełnianie ofert z katalogu InPost i edycja atrybutów wielu ofert naraz. Nie są potrzebne do startu.
>
> Przy każdym kroku podajemy, **kto** go wykonuje: **Ty** (osoba obsługująca sklep) albo **IT** (administrator serwera lub firma hostingowa). Pojęcia techniczne wyjaśnia [Słowniczek](#słowniczek).
>
> **Nazwy na ekranie.** Panel wtyczki wyświetla się w języku WordPressa. Instrukcja podaje etykiety w wersji angielskiej, bo z takiego panelu pochodzą zrzuty ekranu. W Szybkim starcie obok angielskiej etykiety podajemy w nawiasie polską, np. **Connect to InPost** (*Połącz z InPost*).

## Spis treści

**Część I — Start**

- [Kto co robi](#kto-co-robi)
- [Wymagania wstępne](#wymagania-wstępne)
- [Szybki start — 10 kroków](#szybki-start--10-kroków)

**Część II — [Dokumentacja szczegółowa](#dokumentacja-szczegółowa)**

- [Wprowadzenie](#wprowadzenie)
- [1. Instalacja](#1-instalacja) (w tym [Zadania w tle (cron)](#zadania-w-tle-cron) z [wiadomością do IT](#wiadomość-do-administratora--hostingu))
- [2. Połączenie z InPost](#2-połączenie-z-inpost) (w tym [aplikacja w Merchant Portalu](#utwórz-aplikację-w-merchant-portalu))
- [3. Ustawienia](#3-ustawienia)
- [4. Mapowanie kategorii](#4-mapowanie-kategorii)
- [5. Mapowanie atrybutów](#5-mapowanie-atrybutów)
- [6. Wystawianie produktów na InPost](#6-wystawianie-produktów-na-inpost)
- [7. Edycja oferty](#7-edycja-oferty)
- [8. Lista ofert](#8-lista-ofert)
- [9. Zamówienia z InPost](#9-zamówienia-z-inpost)
- [10. E-maile WooCommerce przy zamówieniach InPost](#10-e-maile-woocommerce-przy-zamówieniach-inpost)
- [11. Status integracji i diagnostyka](#11-status-integracji-i-diagnostyka)
- [12. Komendy WP-CLI](#12-komendy-wp-cli) (dla IT)
- [13. Najczęstsze problemy](#13-najczęstsze-problemy) (w tym [Pułapki Redirect URI](#pułapki-redirect-uri) i [Kontakt ze wsparciem](#kontakt-ze-wsparciem))

**Część III — [Funkcje zaawansowane](#funkcje-zaawansowane)**

- [Uzupełnianie ofert z katalogu InPost](#uzupełnianie-ofert-z-katalogu-inpost)
- [Edycja atrybutów wielu ofert](#edycja-atrybutów-wielu-ofert)
- [Inne funkcje opisane w części II](#inne-funkcje-opisane-w-części-ii)

**[Słowniczek](#słowniczek)**

---

## Kto co robi

| Zadanie | Kto | Gdzie |
|---|---|---|
| Instalacja wtyczki z pliku `.zip` | Ty (lub IT) | Panel WordPress → **Plugins** |
| Systemowy cron — tylko przy małym ruchu w sklepie albo wyłączonym WP-Cron | **IT** / hosting | Serwer sklepu |
| Utworzenie aplikacji i danych dostępowych (Client ID, Client Secret) | Ty | Merchant Portal InPost |
| Połączenie wtyczki z InPost, mapowanie kategorii i atrybutów, wystawianie ofert | Ty | Panel WordPress → **InPost** |
| Obsługa zamówień i przesyłek | Ty | Panel WordPress → **WooCommerce → Orders**, **InPost → Orders**, Twoja wtyczka wysyłkowa (np. ShipX) |
| Komendy WP-CLI, logi serwera | **IT** | Serwer sklepu |

---

## Wymagania wstępne

Sprawdź przed rozpoczęciem — braki z tej listy są najczęstszą przyczyną problemów przy pierwszej ofercie.

**Konto i dane dostępowe (Ty)**

- Konto w **Merchant Portalu InPost** z dostępem do tworzenia aplikacji API. Jeśli go nie masz, zwróć się do swojego opiekuna w InPost.
- **Client ID i Client Secret generujesz samodzielnie** w Merchant Portalu, tworząc aplikację dla sklepu ([krok 3](#krok-3--aplikacja-w-merchant-portalu)). InPost nie przesyła tych danych.
- Konto administratora WordPressa (albo rola z uprawnieniem do zarządzania WooCommerce).

**Serwer sklepu (IT)**

- WordPress 6.5 lub nowszy, WooCommerce 8.0 lub nowszy (sprawdzone do 11.1), PHP 8.1 lub nowszy z rozszerzeniami `curl`, `json`, `mbstring` i `openssl`.
- Sklep dostępny publicznie pod adresem **HTTPS** (InPost pobiera zdjęcia ofert tylko po HTTPS, a adres powrotu po logowaniu też musi być HTTPS).
- Działające **zadania w tle**. Zwykle wystarcza wbudowany WP-Cron, który działa przy odwiedzinach strony. Przy małym ruchu albo wyłączonym WP-Cron potrzebny jest systemowy cron uruchamiany co minutę ([Zadania w tle (cron)](#zadania-w-tle-cron)).

**Produkty (Ty)** — przed wystawieniem ofert:

- waluta sklepu **PLN** (InPost sprzedaje w PLN; wtyczka wysyła cenę w walucie sklepu),
- **cena** większa od zera i ustawiona **klasa podatkowa** produktu (gdy stawki nie da się ustalić, wtyczka użyje **Default VAT rate** — domyślnie 23%),
- co najmniej jedno **zdjęcie** dostępne z internetu pod adresem **HTTPS** (zdjęć po HTTP InPost nie przyjmuje),
- **EAN/GTIN** z poprawną cyfrą kontrolną albo **marka + numer producenta (MPN)** — [Co produkt musi spełniać](#co-produkt-musi-spełniać),
- nazwa, marka i opis (opis krótszy niż 100 znaków daje ostrzeżenie),
- **kategoria produktu** WooCommerce, którą zmapujesz na kategorię InPost,
- dla produktów objętych GPSR — dane producenta (nazwa oraz e-mail lub telefon) i informacje o bezpieczeństwie.

**Przesyłki (Ty, opcjonalnie)**

- Wtyczka importuje zamówienia z typem dostawy i kodem paczkomatu, ale **nie tworzy przesyłek ani etykiet**. Przesyłki przygotowujesz w swoim zwykłym procesie, np. we wtyczce **InPost ShipX** — [ShipX i zamówienia z marketplace](#shipx-i-zamówienia-z-marketplace).

---

## Szybki start — 10 kroków

Wykonuj kroki po kolei. Każdy kończy się punktem kontrolnym **✅ Sukces, gdy…** — nie przechodź dalej, dopóki go nie zobaczysz. Szczegóły są pod linkiem **Więcej**.

### Krok 1 — Instalacja wtyczki

**Kto:** Ty (plik `.zip`) albo IT.

1. Pobierz plik ZIP wtyczki z [GitHub Releases](https://github.com/InPost-VonHalsky/InPost-vonHalsky-WooCommerce/releases) (sekcja *Assets*). Nie używaj przycisku **Code → Download ZIP** — taki plik nie zawiera potrzebnych bibliotek.
2. W panelu WordPress otwórz **Plugins → Add New → Upload Plugin** (*Wtyczki → Dodaj nową → Wyślij wtyczkę na serwer*), wskaż plik i kliknij **Install Now**, a potem **Activate Plugin**.

✅ **Sukces, gdy** w menu po lewej widzisz pozycję **InPost** z podmenu **Start**, **Offers**, **Orders**, **Category mapping**, **Attribute mapping**, **Events**, **Settings** i **Status**, a u góry ekranu nie ma czerwonego komunikatu o brakujących wymaganiach.

Więcej: [1. Instalacja](#1-instalacja).

### Krok 2 — Zadania w tle (cron)

**Kto:** Ty (sprawdzenie). IT / hosting — tylko jeśli potrzebny jest systemowy cron.

Wtyczka wykonuje w tle pobieranie zamówień, wysyłanie zmian ofert oraz odświeżanie statusów i katalogu. **Bez działających zadań w tle oferty nie zmieniają statusu, a zamówienia nie trafiają do sklepu.**

**Zwykle nie musisz nic konfigurować.** WordPress ma wbudowany WP-Cron, który uruchamia zadania przy odwiedzinach sklepu. WooCommerce uruchamia je także wtedy, gdy ktoś pracuje w panelu administracyjnym. Przy regularnym ruchu w sklepie to wystarcza.

Systemowy cron (harmonogram serwera, niezależny od ruchu) jest potrzebny, gdy:

- sklep ma mały ruch — zadania czekają wtedy na kolejne odwiedziny, np. zamówienie opłacone w nocy trafi do WooCommerce dopiero rano;
- hosting wyłączył WP-Cron (`DISABLE_WP_CRON`) — bez systemowego crona zadania nie ruszą wcale;
- poniższy punkt kontrolny pokazuje opóźnienia.

Wtedy prześlij administratorowi lub firmie hostingowej [gotową wiadomość](#wiadomość-do-administratora--hostingu) z prośbą o systemowego crona co minutę.

✅ **Sukces, gdy** w **InPost → Status** (*InPost → Stan*) w tabeli kontroli wiersze **Action Scheduler**, **Job queue** i **Cron** (jeśli jest widoczny) nie pokazują ostrzeżeń, a w **WooCommerce → Status → Scheduled Actions**, karta **Pending**, zadania z grupy `inpost-vonhalsky` nie czekają dłużej niż kilka minut po terminie.

Więcej: [Zadania w tle (cron)](#zadania-w-tle-cron).

### Krok 3 — Aplikacja w Merchant Portalu

**Kto:** Ty.

1. W WordPressie otwórz **InPost → Settings** (*InPost → Ustawienia*). W panelu **Connection status** (*Stan połączenia*) zaznacz i skopiuj adres z wiersza **Redirect URL to register with InPost** (*Adres przekierowania do zgłoszenia w InPost*).
2. Zaloguj się do [Merchant Portalu](https://account.inpost-group.com/auth?client_id=merchant-portal&nrc=1) i utwórz aplikację zgodnie z [dokumentacją API InPost](https://inpsa-api-portal.inpost-group.com/#) (menu **Docs → Configuration**).
3. Jako **Redirect URI** wklej adres skopiowany w punkcie 1 — bez żadnych zmian.
4. W sekcji **Scope** zaznacz **wszystkie pięć** zakresów z [listy wymaganych scope'ów](#utwórz-aplikację-w-merchant-portalu) i kliknij **Zapisz zmiany**.
5. Skopiuj **Client ID** i **Client Secret**. Secret traktuj jak hasło.

✅ **Sukces, gdy** masz Client ID i Client Secret, a aplikacja w portalu ma zapisany Redirect URI i 5 zaznaczonych scope'ów.

Więcej: [Utwórz aplikację w Merchant Portalu](#utwórz-aplikację-w-merchant-portalu).

### Krok 4 — Połączenie z InPost

**Kto:** Ty.

1. W **InPost → Settings**, sekcja **Connection** (*Połączenie*), sprawdź, że pole **InPost sandbox** (*Sandbox InPost*) jest **wyłączone**. Dane z Merchant Portalu są produkcyjne, a wtyczka domyślnie łączy się z produkcją — nie zmieniaj adresów API.
2. Wpisz **Client ID** i **Client Secret** → kliknij **Save settings** (*Zapisz ustawienia*).
3. W panelu **Connection status** kliknij **Connect to InPost** (*Połącz z InPost*). Otworzy się strona logowania InPost: zaloguj się kontem Merchant Portalu i zatwierdź dostęp aplikacji do konta (ekran zgody). Okno zamknie się samo.
4. Z listy **Organization** (*Organizacja*) wybierz organizację sklepu (gdy lista jest pusta, kliknij **Refresh organization list** — *Odśwież listę organizacji*) → **Save settings**.
5. Kliknij **Test connection** (*Testuj połączenie*), a potem **Test API** (*Testuj API*).

✅ **Sukces, gdy** panel pokazuje stan **CONNECTED** i komunikat **Connected to InPost.** (*Połączono z InPost.*), **Test connection** kończy się sukcesem, a **Test API** pokazuje liczbę pobranych kategorii.

Więcej: [2. Połączenie z InPost](#2-połączenie-z-inpost). Błąd przy logowaniu? [Pułapki Redirect URI](#pułapki-redirect-uri).

### Krok 5 — Pierwsze pobranie kategorii

**Kto:** Ty.

Wtyczka odświeża katalog kategorii InPost automatycznie raz na dobę (domyślnie o 02:00). Nie czekaj do nocy — pierwsze pobranie uruchom ręcznie:

1. Otwórz **InPost → Status** i kliknij **Sync categories** (*Synchronizuj kategorie*).
2. Po pobraniu kategorii wtyczka sama uruchomi pobieranie atrybutów. Pierwsze pobranie atrybutów obejmuje wszystkie kategorie InPost i może trwać nawet kilkadziesiąt minut — w tym czasie możesz przejść do kroku 6.

✅ **Sukces, gdy** w sekcji **Recent syncs** (*Ostatnie synchronizacje*) przebieg kategorii ma status **COMPLETED**, a **InPost → Category mapping** pokazuje formularz **New mapping** (*Nowe powiązanie*).

Więcej: [Kiedy możesz rozpocząć mapowanie](#kiedy-możesz-rozpocząć-mapowanie).

### Krok 6 — Domyślne dane ofert

**Kto:** Ty.

W **InPost → Settings** uzupełnij raz dane, które trafiają do każdej oferty:

- **Offers** (*Oferty*) — **Default shipping time (days)**, **Default VAT rate**, **Default returns policy** i **Default complaints policy**,
- **Product field mapping** (*Mapowanie pól produktu*) — z których pól produktu brać EAN, markę i numer producenta, jeśli sklep trzyma je w niestandardowych polach,
- **Manufacturer and GPSR** (*Producent i GPSR*) — domyślne dane producenta i informacje o bezpieczeństwie produktu (albo zaznacz, że produkty nie wymagają informacji GPSR),
- **InPost prices** (*Ceny InPost*) — zostaw domyślne (ceny jak w sklepie) albo ustaw zmianę procentową i zaokrąglenie.

Kliknij **Save settings**.

✅ **Sukces, gdy** po zapisie u góry ekranu widać komunikat o zapisaniu ustawień, bez czerwonych błędów pól.

Więcej: [3. Ustawienia](#3-ustawienia).

### Krok 7 — Mapowanie kategorii

**Kto:** Ty.

1. Otwórz **InPost → Category mapping** (*Mapowanie kategorii*).
2. W **New mapping** wpisz co najmniej dwa znaki nazwy kategorii InPost i wybierz kategorię końcową (albo kliknij **Browse tree** — *Przeglądaj drzewo*).
3. W **Store categories** (*Kategorie sklepu*) zaznacz kategorie WooCommerce z produktami do wystawienia → **Add mapping** (*Dodaj powiązanie*).
4. Powtórz dla każdej kategorii sklepu, z której chcesz wystawiać.

✅ **Sukces, gdy** kategorie produktów pilotażowych są na liście **Existing mappings** (*Istniejące powiązania*), a w **InPost → Status** kontrola **Store category mapping** nie pokazuje ostrzeżenia.

Więcej: [4. Mapowanie kategorii](#4-mapowanie-kategorii).

### Krok 8 — Mapowanie atrybutów

**Kto:** Ty.

1. Otwórz **InPost → Attribute mapping** (*Mapowanie atrybutów*). Kategorie z brakami są na górze listy.
2. Kliknij kategorię i dla każdego atrybutu **wymaganego** wskaż źródło wartości: atrybut WooCommerce, pole produktu albo stałą wartość, i zapisz zmiany.
3. Dla atrybutów słownikowych (lista wartości InPost) sprawdź, czy wartości sklepu mają odpowiedniki — [Wartości słownikowe](#wartości-słownikowe).

✅ **Sukces, gdy** kategorie produktów pilotażowych mają status **COMPLETE** (zamiast np. **4 MISSING**).

Więcej: [5. Mapowanie atrybutów](#5-mapowanie-atrybutów).

### Krok 9 — Pilotaż: 1–3 produkty

**Kto:** Ty.

Zanim wystawisz cały katalog, sprawdź proces na kilku produktach:

1. **Products → All Products** (*Produkty → Wszystkie produkty*) — zaznacz 1–3 produkty → z **Bulk actions** wybierz **List on InPost** (*Wystaw na InPost*) → **Apply**.
2. Sprawdź podgląd: **Ready** (gotowy), **With warnings** (z ostrzeżeniami), **Blocked** (zablokowany — zostanie pominięty). Kliknij przycisk tworzenia ofert roboczych (**Create draft offers for N products**).
3. Otwórz **InPost → Offers** (*InPost → Oferty*), kliknij **Edit** przy ofercie, popraw błędy z panelu walidacji i kliknij **Save and send to InPost** (*Zapisz i wyślij do InPost*). Możesz też zaznaczyć oferty na liście i użyć akcji masowej **Send to InPost** (*Wyślij do InPost*).
4. Obserwuj status na liście ofert: **Sent** → **Processing** (InPost sprawdza ofertę) → **Created** → **Published**.

✅ **Sukces, gdy** oferty mają status **Published** (*Opublikowana*). Sprawdzenie przez InPost może chwilę potrwać — wtyczka odświeża statusy sama (domyślnie co 3–5 minut); przy pojedynczej ofercie możesz kliknąć **Refresh**. Status **Rejected**, **Validation error** lub **Not created**: [Rozpoznaj status oferty](#rozpoznaj-status-oferty).

Potem wystaw resztę produktów tak samo. Więcej: [6. Wystawianie produktów na InPost](#6-wystawianie-produktów-na-inpost), [7. Edycja oferty](#7-edycja-oferty).

### Krok 10 — Zamówienia i przesyłki

**Kto:** Ty.

1. Zamówienia z InPost pojawiają się w **InPost → Orders** (*InPost → Zamówienia*) oraz jako zwykłe zamówienia w **WooCommerce → Orders** — po opłaceniu przez kupującego, zwykle w ciągu kilkunastu minut (import co 10 minut, zdarzenia co 5 minut). Zamówienia nieopłacone (**Awaiting payment**) nie są jeszcze tworzone w sklepie.
2. W **InPost → Settings → Transactional emails** (*E-maile transakcyjne*) zostaw włączone **Block selected emails for InPost orders** (*Blokuj wybrane e-maile dla zamówień z InPost*) — InPost sam powiadamia kupującego.
3. Przesyłkę przygotuj w swoim zwykłym procesie (np. we wtyczce InPost ShipX), korzystając z kodu paczkomatu widocznego w zamówieniu.

✅ **Sukces, gdy** pierwsze zamówienie z InPost jest widoczne w **WooCommerce → Orders** ze statusem **Processing** (*W trakcie realizacji*).

Więcej: [9. Zamówienia z InPost](#9-zamówienia-z-inpost), [10. E-maile WooCommerce przy zamówieniach InPost](#10-e-maile-woocommerce-przy-zamówieniach-inpost).

> **Na bieżąco:** **InPost → Status** pokazuje, czy wszystko działa i co wymaga uwagi — [11. Status integracji i diagnostyka](#11-status-integracji-i-diagnostyka).

---

## Dokumentacja szczegółowa

Poniżej opis każdego ekranu i ustawienia wtyczki, w kolejności Szybkiego startu.

## Wprowadzenie

Wtyczka łączy sklep WooCommerce z marketplace InPost. Z danych produktów sklepu tworzy oferty w InPost, pomaga utrzymywać je zgodne ze zmianami produktów i pobiera zamówienia marketplace do WooCommerce. Dzięki temu możesz obsługiwać oferty i zamówienia z poziomu panelu sklepu.

Po aktywacji wtyczki w panelu WordPress pojawia się menu **InPost**. Strona **Start** zawiera krótkie wprowadzenie i odnośniki do ekranów wtyczki.

### Ekrany menu InPost

| Ekran | Do czego służy |
|---|---|
| **Start** | Pokazuje krótką informację o integracji i odnośniki do ekranów wtyczki. |
| **Offers** | Pozwala przeglądać oferty wysłane do InPost, ich statusy i dostępne działania. |
| **Orders** | Pokazuje zamówienia pobrane z InPost i stan ich importu do WooCommerce. |
| **Category mapping** | Łączy kategorie produktów sklepu z kategoriami InPost. |
| **Attribute mapping** | Wskazuje, z których danych produktu pobierać wartości atrybutów InPost. |
| **Events** | Pokazuje zdarzenia ofert i zamówień otrzymane z InPost, pomocne przy wyjaśnianiu zmian statusu. |
| **Settings** | Zawiera połączenie z InPost oraz wartości domyślne, harmonogramy i ustawienia diagnostyczne. |
| **Status** | Pokazuje, czy połączenie i pozostałe elementy integracji są gotowe do pracy. |

Polecenie **List products on InPost** nie jest osobną pozycją menu. Otwierasz je z listy produktów WooCommerce.

Kolejność pierwszej konfiguracji opisuje [Szybki start — 10 kroków](#szybki-start--10-kroków).

### Co dzieje się automatycznie po konfiguracji

Po połączeniu konta i ustawieniu mapowań wtyczka wykonuje część zadań w tle. Nie wystawia jednak automatycznie wszystkich produktów. Nadal wybierasz produkty, sprawdzasz podgląd, uzupełniasz ofertę i wysyłasz ją do InPost.

Przepływ pracy: weryfikacja instalacji -> połączenie API -> synchronizacja i mapowanie kategorii oraz atrybutów -> przygotowanie produktów -> sprawdzenie i wysłanie ofert -> obsługa zamówień.

| Zadanie | Domyślna częstotliwość |
|---|---|
| **Category and attribute sync** | Raz na dobę o 02:00. Pobiera aktualny katalog kategorii i atrybutów. |
| **Event sync** | Co 5 minut. Pobiera zdarzenia dotyczące ofert i zamówień. |
| **Order sync** | Co 10 minut. Pobiera nowe zamówienia i importuje je do WooCommerce po płatności. |
| **Submission of changed offers** | Co 5 minut. Wysyła śledzone zmiany w ofertach po zmianie produktu. |
| **Command status checks** | Co 3 minuty. Sprawdza wynik wysłanych poleceń. |
| **Refreshing the oldest offers** | Co 5 minut. Odświeża statusy najdłużej nieaktualizowanych ofert. |
| **Cleanup** | Raz na dobę. Porządkuje dane integracji. |

Zadania działają zgodnie z ustawieniem **InPost -> Settings -> Schedules**. Ich rzeczywisty czas zależy też od działania WP-Cron i kolejki **Scheduled Actions**. Jeśli zadania nie ruszają, sprawdź **InPost -> Status** i poproś administratora sklepu o kontrolę harmonogramu.

Ty nadal synchronizujesz kategorie i atrybuty, tworzysz mapowania, wybierasz produkty, sprawdzasz błędy i wysyłasz oferty. Wtyczka może automatycznie oznaczyć do wysłania zmiany ceny, stanu magazynowego, stawki podatku i zdjęć, jeśli włączono **Mark offers for submission after a product change**.


### Jak czytać tę instrukcję

- Pogrubiony tekst oznacza etykietę widoczną na ekranie. Panel wtyczki wyświetla się w języku WordPressa; instrukcja podaje etykiety z panelu w wersji angielskiej (z takiego panelu pochodzą zrzuty ekranu). W WordPressie po polsku te same pola i przyciski mają polskie nazwy, np. **Settings** to *Ustawienia*, a **Connect to InPost** to *Połącz z InPost*.
- Zapis **InPost -> Settings** oznacza, że najpierw otwierasz menu **InPost**, a potem wybierasz **Settings**.
- Kroki są zapisane jako listy numerowane. Wykonuj je w podanej kolejności.

![Strona startowa InPost i menu w panelu sklepu](../img/user-guide/00-01-inpost-start.png)
*Rys. Strona startowa InPost z odnośnikami do ekranów wtyczki.*


## 1. Instalacja

### Wymagania

| Element | Wymaganie |
|---|---|
| WordPress | Wersja 6.5 lub nowsza. |
| WooCommerce | Wersja 8.0 lub nowsza, zainstalowana i aktywna przed aktywacją wtyczki. Wtyczka była sprawdzana do wersji 11.1. |
| Zadania w tle | WooCommerce musi udostępniać działającą usługę zadań w tle. Wtyczka używa jej do automatycznych synchronizacji. |
| PHP | Wersja 8.1 lub nowsza. |
| Rozszerzenia PHP na hostingu | `curl`, `json`, `mbstring` i `openssl`. Jeśli któregoś brakuje, poproś administratora serwera lub firmę hostingową o włączenie. |
| Magazyn zamówień | Obsługiwane są zarówno HPOS, jak i klasyczny sposób przechowywania zamówień WooCommerce. Nie musisz zmieniać tego ustawienia. |

### Instalacja z pliku ZIP

1. Pobierz paczkę ZIP wtyczki z [GitHub Releases](https://github.com/InPost-VonHalsky/InPost-vonHalsky-WooCommerce/releases).
2. W panelu WordPress otwórz **Plugins -> Add New -> Upload Plugin**.
3. W polu **Plugin zip file** wskaż pobrany plik ZIP.
4. Kliknij **Install Now** i poczekaj na zakończenie instalacji.
5. Na ekranie podsumowania kliknij **Activate Plugin**.

Po aktywacji w menu administracyjnym pojawia się **InPost**. Otwórz **InPost -> Start**, aby zobaczyć odnośniki do ekranów wtyczki. Jeśli wymagane wersje lub rozszerzenia PHP nie są dostępne, panel pokaże komunikat administracyjny z informacją, czego brakuje.

Menu **InPost** wymaga uprawnienia WordPressa `manage_inpost_vonhalsky`. Wtyczka przydziela je rolom, które zarządzają WooCommerce, oraz administratorom. Jeśli używasz własnej roli i nie widzisz menu, poproś administratora sklepu o sprawdzenie uprawnienia. Więcej informacji znajdziesz w rozdziale 13.


![Wiersz wtyczki na liście wtyczek WordPress](../img/user-guide/01-01-plugin-row.png)
*Rys. Wiersz wtyczki po aktywacji. Link Deactivate oznacza, że wtyczka jest aktywna.*

### Zadania w tle (cron)

**Cron** to harmonogram zadań — automatycznie uruchamia wskazane polecenie, np. co minutę. Wtyczka wykonuje w tle całą synchronizację z InPost: pobiera zamówienia i zdarzenia, wysyła zmiany ofert, sprawdza wyniki wysłanych poleceń i odświeża katalog kategorii. Zadania trafiają do kolejki WooCommerce (**WooCommerce -> Status -> Scheduled Actions**, grupa `inpost-vonhalsky`). Kolejkę uruchamia WP-Cron przy odwiedzinach sklepu, a WooCommerce dodatkowo przy pracy w panelu administracyjnym (najwyżej raz na minutę).

**Systemowy cron nie jest obowiązkowy.** Przy regularnym ruchu w sklepie WP-Cron wystarcza i nie trzeba nic konfigurować. Ma jednak dwa ograniczenia:

- gdy przez dłuższy czas nikt nie odwiedza sklepu ani panelu, zadania czekają — zamówienia i zmiany statusów ofert pojawią się dopiero po kolejnych odwiedzinach;
- na niektórych hostingach WP-Cron jest wyłączony (stała `DISABLE_WP_CRON` w `wp-config.php`) — wtedy bez systemowego crona zadania nie ruszają wcale.

Dlatego w sklepach o małym ruchu, a zawsze przy wyłączonym WP-Cron, zalecamy, aby **administrator serwera lub firma hostingowa** ustawili systemowego crona uruchamianego co minutę. W panelu WordPress nie da się tego zrobić — najprościej przekazać im gotową wiadomość poniżej.

**Ręcznie robisz tylko konfigurację połączenia, mapowania i wybór produktów do wystawienia** — po tym aktualizacje ofert i import zamówień odbywają się automatycznie.

#### Wiadomość do administratora / hostingu

Skopiuj, uzupełnij adres sklepu i wyślij administratorowi lub do pomocy technicznej hostingu:

> Dzień dobry,
>
> proszę o dodanie zadania cron dla sklepu WordPress/WooCommerce pod adresem [adres sklepu]. Zadanie ma być uruchamiane **co minutę**, z konta użytkownika, na którym działa sklep. Jeśli na serwerze jest WP-CLI:
>
> `* * * * * cd /ścieżka/do/wordpressa && wp cron event run --due-now --quiet`
>
> gdzie `/ścieżka/do/wordpressa` to katalog, w którym jest plik `wp-config.php`. Jeśli WP-CLI nie jest dostępne, proszę o wywoływanie co minutę adresu:
>
> `* * * * * curl -s "https://[adres sklepu]/wp-cron.php?doing_wp_cron" > /dev/null 2>&1`
>
> Po uruchomieniu crona można dodać w `wp-config.php` wiersz `define( 'DISABLE_WP_CRON', true );`, aby WordPress nie uruchamiał zadań przy odwiedzinach strony.
>
> Dziękuję.

Po ustawieniu crona sprawdź **InPost -> Status**. Gdy WP-Cron jest wyłączony, w tabeli kontroli pojawia się wiersz **Cron**: **OK** oznacza, że systemowy cron uruchamia zadania, a **WARNING** — że zadania czekają ponad 10 minut. Szczegóły: [Zadania działające w tle](#zadania-działające-w-tle).

### Aktualizacja wtyczki

1. Pobierz paczkę ZIP nowszej wersji z [GitHub Releases](https://github.com/InPost-VonHalsky/InPost-vonHalsky-WooCommerce/releases).
2. Otwórz **Plugins -> Add New -> Upload Plugin**.
3. Wskaż ZIP nowej wersji w polu **Plugin zip file** i kliknij **Install Now**.
4. Jeśli WordPress rozpozna istniejącą wersję, potwierdź jej zastąpienie zgodnie z komunikatem na ekranie.
5. Po zakończeniu sprawdź, czy przy wtyczce nadal widzisz link **Deactivate**. Oznacza to, że pozostaje aktywna.

Aktualizacja nie usuwa ustawień ani zapisanych danych integracji. Produkty i zamówienia WooCommerce również pozostają w sklepie.

### Dezaktywacja i usunięcie

Dezaktywacja i usunięcie wtyczki to dwie różne czynności.

1. Otwórz **Plugins -> Installed Plugins**.
2. Przy wtyczce kliknij **Deactivate**, jeśli chcesz ją tylko wyłączyć. Zaplanowane zadania integracji zostaną zatrzymane, ale ustawienia, mapowania i pozostałe dane integracji pozostaną w sklepie.
3. Jeśli chcesz usunąć wtyczkę, po dezaktywacji wybierz **Delete** i potwierdź usunięcie w panelu WordPress.

Po trwałym usunięciu wtyczki zapisane dane dostępowe do InPost i główne ustawienia wtyczki są usuwane. Domyślnie dane integracji, takie jak mapowania kategorii i atrybutów, mapowania pól produktu, historia ofert oraz zapisane informacje o zamówieniach marketplace, pozostają w sklepie. Produkty i zamówienia WooCommerce również nie są usuwane.

Jeśli administrator witryny wcześniej włączył usuwanie danych integracji przy odinstalowaniu, usunięte zostaną także mapowania pól produktu i pozostałe zapisane dane integracji. W razie wątpliwości przed usunięciem wtyczki skontaktuj się z osobą administrującą witryną.


## 2. Połączenie z InPost

Wtyczka łączy się z InPost przez **aplikację** utworzoną w Merchant Portalu InPost. **Client ID i Client Secret generujesz samodzielnie** w Merchant Portalu, tworząc aplikację dla sklepu — InPost nie przesyła tych danych. Nie wpisuj w te pola danych logowania do panelu WordPress ani do konta klienta.

Potrzebujesz konta w **Merchant Portalu InPost** z dostępem do tworzenia aplikacji API. Jeśli go nie masz, zwróć się do swojego opiekuna w InPost.

### Utwórz aplikację w Merchant Portalu

1. W WordPressie otwórz **InPost -> Settings** i w panelu **Connection status** skopiuj adres z wiersza **Redirect URL to register with InPost**. Zwykle ma postać `https://twoj-sklep.pl/wp-json/inpost-vonhalsky/v1/oauth/callback`.
2. Zaloguj się do [Merchant Portalu](https://account.inpost-group.com/auth?client_id=merchant-portal&nrc=1) i utwórz aplikację zgodnie z [dokumentacją API InPost](https://inpsa-api-portal.inpost-group.com/#) (menu **Docs → Configuration**).
3. Jako **Redirect URI** wklej adres skopiowany w punkcie 1. Adres musi być **identyczny** — ten sam protokół (`https`), domena (z `www` lub bez) i ścieżka, bez dodatkowego ukośnika na końcu.
4. W sekcji **Scope** zaznacz **wszystkie pięć** zakresów z tabeli poniżej i kliknij **Zapisz zmiany**.
5. Skopiuj wygenerowany **Client ID** i **Client Secret**.

| Scope | Po co wtyczce |
|---|---|
| `api:categories:read` | Pobieranie drzewa kategorii i atrybutów InPost |
| `api:offers:read` | Odczyt ofert: statusy, wyniki weryfikacji, zdarzenia ofert |
| `api:offers:write` | Tworzenie i aktualizacja ofert: ceny, stany, zdjęcia, atrybuty, zamykanie i wznawianie |
| `api:orders:read` | Import zamówień i zdarzeń zamówień |
| `api:orders:write` | Operacje na zamówieniach — wtyczka prosi o ten zakres przy połączeniu |

> **Brakujący scope** objawia się zwykle tak, że połączenie się udaje, a potem część operacji kończy się błędem uprawnień (np. brak kategorii albo błąd przy wysyłaniu oferty). Zaznacz brakujące zakresy w portalu, kliknij **Zapisz zmiany**, a we wtyczce kliknij **Reconnect**.

**Client Secret traktuj jak hasło**: nie przesyłaj go e-mailem ani czatem, przechowuj w menedżerze haseł. Jeśli w portalu wygenerujesz Client Secret ponownie, poprzedni przestaje działać — wpisz nowy we wtyczce, zapisz ustawienia i połącz sklep ponownie.

### Wpisz dane dostępowe i rozpocznij autoryzację

1. Otwórz **InPost -> Settings**.
2. Wpisz **Client ID** i **Client Secret** wygenerowane w Merchant Portalu.
3. Kliknij **Save settings**.
4. W panelu **Connection status** kliknij **Connect to InPost**.
5. W otwartym oknie InPost zaloguj się, jeśli zostanie wyświetlona prośba, a następnie potwierdź dostęp wymagany do obsługi ofert i zamówień sklepu.
6. Po zakończeniu autoryzacji okno zamknie się, a ekran ustawień pokaże stan **CONNECTED** oraz komunikat **Connected to InPost.**

Jeśli przeglądarka zablokuje dodatkowe okno, autoryzacja otworzy się w bieżącej karcie. Po powrocie do ustawień sprawdź, czy stan zmienił się na **CONNECTED**. Jeśli autoryzacja nie zakończy się, przeczytaj komunikat obok statusu, popraw dane albo sprawdź w Merchant Portalu Redirect URI i zakresy (scope) aplikacji.

Po zapisaniu **Client Secret** panel nie pokazuje jego wartości. Pole pozostaje puste, a zapisany sekret jest oznaczony jako zachowany. Pozostaw to pole puste podczas kolejnych zapisów ustawień, jeśli nie chcesz zmieniać sekretu.

### Wybierz organizację

1. Po połączeniu otwórz listę **Organization**.
2. Wybierz organizację sklepu, w której mają działać oferty i zamówienia.
3. Jeśli na liście nie ma oczekiwanej organizacji, kliknij **Refresh organization list** i ponownie otwórz listę.
4. Kliknij **Save settings**, aby zapisać wybór.

Lista organizacji jest pobierana z konta InPost. Wtyczka próbuje uzupełnić ją automatycznie, gdy lista jest jeszcze pusta. Wybierz właściwą organizację, nie pozostawiaj pustego pola.

### Odczytaj stan połączenia

| Stan na ekranie | Co oznacza |
|---|---|
| **CONNECTED** | Wtyczka może uzyskać ważny dostęp do InPost. Token odnawia się automatycznie, gdy jest potrzebny. |
| **NOT CONNECTED** | Wtyczka nie ma w tej chwili działającego dostępu. Sprawdź komunikat obok statusu, uzupełnij brakujące dane lub połącz sklep ponownie. |

Przy stanie **CONNECTED** panel może również pokazywać czas pozostały do wygaśnięcia tokenu. Samo wygaśnięcie nie oznacza problemu, ponieważ wtyczka odnawia dostęp automatycznie. Gdy InPost unieważni autoryzację albo dane logowania przestaną być dostępne, panel wyświetli informację, że trzeba połączyć się ponownie.

![Panel stanu połączenia na ekranie ustawień](../img/user-guide/02-01-connection-status.png)
*Rys. Panel pokazuje stan połączenia i przyciski dostępne dla konta.*

### Przyciski testowe

- **Test connection** sprawdza, czy wtyczka może uzyskać token dostępu. Nie potwierdza samodzielnie, że konto ma dostęp do API.
- **Test API** wykonuje uwierzytelnione, tylko odczytujące zapytanie do API InPost. Wynik potwierdza odpowiedź API i pokazuje liczbę pobranych kategorii najwyższego poziomu albo błąd.

Są to dwa różne sprawdzenia. Użyj **Test connection**, gdy podejrzewasz problem z autoryzacją. Użyj **Test API**, gdy autoryzacja działa, ale chcesz sprawdzić dostęp sklepu do danych InPost.

### Gdy test się nie powiedzie

1. Jeśli **Test connection** kończy się błędem, sprawdź **Client ID**, **Client Secret** (porównaj je z aplikacją w Merchant Portalu) oraz adresy w aktywnym środowisku. Zapisz poprawki i kliknij **Reconnect**.
2. Jeśli **Test connection** działa, ale **Test API** nie, sprawdź wybraną wartość **Organization**, adres **API URL** oraz dostęp konta InPost do API. Kliknij **Reconnect**, a potem ponów **Test API**.
3. Otwórz **InPost -> Status** i logi w **WooCommerce -> Status -> Logs**. Jeśli komunikat nadal nie wskazuje przyczyny, przekaż go administratorowi sklepu lub opiekunowi konta InPost.

### Zmień środowisko API

Pole **InPost sandbox** wybiera zestaw adresów API. Domyślnie używane są adresy produkcyjne.

| Ustawienie | Adres API | Adres logowania | **Organization endpoint (optional)** |
|---|---|---|---|
| **InPost sandbox** wyłączone (domyślnie) | **API URL**: `https://api.inpost-group.com/inpsa` | **Authorization service URL**: `https://account.inpost-group.com/oauth2/authorize` | `https://api.inpost-group.com/organizations` |
| **InPost sandbox** włączone | **API URL — sandbox**: `https://stage-api.inpost-group.com/inpsa` | **Authorization service URL — sandbox**: `https://stage-account.inpost-group.com/oauth2/authorize` | `https://stage-api.inpost-group.com/organizations` |

1. W **InPost -> Settings -> Connection** włącz albo wyłącz **InPost sandbox**.
2. Sprawdź parę adresów w wierszu wybranego środowiska. Jeśli InPost podał Ci inne adresy, wpisz je w odpowiednich polach.
3. Pozostaw **Organization endpoint (optional)** puste, jeśli InPost nie podał osobnego adresu. Wtyczka wyznaczy go na podstawie aktywnego **API URL**.
4. Kliknij **Save settings**, aby zapisać ustawienie środowiska i adresy.
5. Kliknij **Reconnect** i przejdź autoryzację dla wybranego środowiska. Zmiana **InPost sandbox** sama nie odświeża tokenu.
6. Sprawdź **Organization**. Jeśli nie ma organizacji z tego środowiska, kliknij **Refresh organization list**, wybierz właściwą wartość i kliknij **Save settings**. Na koniec uruchom **Test API**.

**Test mode** to osobne ustawienie. Nie zastępuje **InPost sandbox** i nie zmienia adresów API.


### Ponowne połączenie i rozłączenie

- Kliknij **Reconnect**, aby ponownie przejść autoryzację InPost. Po udanym połączeniu wtyczka używa nowych danych dostępu. Mapowania, oferty i zamówienia zapisane w sklepie nie są przez to usuwane.
- Kliknij **Disconnect**, a następnie potwierdź decyzję, jeśli chcesz usunąć lokalne tokeny dostępu. Po rozłączeniu synchronizacja wymagająca InPost nie będzie mogła się uwierzytelnić, dopóki ponownie nie połączysz sklepu.

> **Ważne:** **Disconnect** usuwa tokeny tylko po stronie sklepu. Nie cofa zgody ani autoryzacji po stronie InPost. Ustawienia, mapowania, oferty i zamówienia pozostają w sklepie.


## 3. Ustawienia

Otwórz **InPost -> Settings**. Ustawienia pogrupowano według ich przeznaczenia. Zrzuty pokazują ekran i wartości zapisane w jednym sklepie; mogą się one różnić od wartości domyślnych opisanych w tabelach.

### Connection

Tutaj wpisujesz dane wygenerowane w Merchant Portalu, wybierasz organizację i wskazujesz, z którego zestawu adresów korzystać. Szczegóły samego łączenia sklepu opisuje rozdział 2.

| Pole | Do czego służy | Domyślnie / zalecenie |
|---|---|---|
| **Client ID** | Identyfikuje sklep w konfiguracji dostępu InPost. | Puste. Wpisz wartość wygenerowaną w Merchant Portalu. |
| **Client Secret** | Druga część danych dostępowych sklepu. | Puste. Wpisz sekret wygenerowany w Merchant Portalu; po zapisaniu nie jest wyświetlany ponownie. |
| **InPost sandbox** | Wybiera testowy zestaw adresów zamiast zestawu standardowego. | Wyłączone. Włącz tylko wtedy, gdy InPost przekazał dane do testów. |
| **API URL** | Adres podstawowej usługi InPost, używany, gdy **InPost sandbox** jest wyłączone. | Wstępnie ustawiony adres produkcyjny. Nie zmieniaj, jeśli InPost nie zaleci inaczej. |
| **Authorization service URL** | Adres usługi, która otwiera logowanie i zgodę na połączenie z InPost. | Wstępnie ustawiony adres produkcyjny. Zostaw bez zmian, o ile InPost nie zaleci inaczej. |
| **API URL — sandbox** | Adres API używany po włączeniu **InPost sandbox**. | Wstępnie ustawiony adres testowy. Zostaw bez zmian, o ile InPost nie zaleci inaczej. |
| **Authorization service URL — sandbox** | Adres logowania InPost używany po włączeniu **InPost sandbox**. | Wstępnie ustawiony adres testowy. Zostaw bez zmian, o ile InPost nie zaleci inaczej. |
| **Organization endpoint (optional)** | Opcjonalny adres pobierania listy organizacji. | Puste. Pozostaw puste, aby wtyczka wyznaczyła go automatycznie. |
| **Organization** | Określa, w której organizacji InPost działa sklep. | Nie wybrano. Połącz sklep, wybierz właściwą organizację i zapisz ustawienie. |
| **Offer language** | Ustawia język danych ofert wysyłanych do InPost. | **PL**. API obecnie przyjmuje tylko język polski, dlatego lista może być zablokowana. |
| **Test mode** | Włącza specjalny tryb komunikacji z usługą mock InPost. | Wyłączone. Włącz tylko na prośbę InPost; nie zastępuje ustawienia **InPost sandbox**. |

![Pola połączenia na ekranie ustawień](../img/user-guide/03-01-connection-settings.png)
*Rys. Pola sekcji Connection. Wartości wrażliwe na zrzucie są zamazane.*

### Offers

Ta sekcja określa domyślne zachowanie ofert. Wartości domyślne stosuj, jeśli odpowiadają zasadom sklepu.

| Pole | Do czego służy | Domyślnie / zalecenie |
|---|---|---|
| **Automatic sync** | Oznacza ofertę do ponownego wysłania po zmianie produktu. Wysyłka odbywa się później w tle. | Włączone. Zostaw włączone, jeśli chcesz utrzymywać ofertę zgodną ze zmianami produktu. |
| **InPost catalogue hints** | Przy tworzeniu ofert roboczych uzupełnia puste pola (marka, model, numer producenta, wymiary, atrybuty) z katalogu InPost i mapuje niezmapowaną kategorię sklepu na kategorię z katalogu. | Włączone. |
| **Hints by name** | Pozwala szukać w katalogu InPost po nazwie produktu, gdy produkt nie ma EAN. | Włączone. Wyłącz, jeśli podpowiedzi mają korzystać wyłącznie z EAN. |
| **Hint attributes by name** | Dopasowuje atrybuty z katalogu po nazwie, gdy ich identyfikator nie pasuje do kategorii oferty. | Włączone. |
| **Hint cache lifetime (s)** | Jak długo odpowiedzi katalogu (także „nie znaleziono”) są pamiętane. 0 wyłącza pamięć. | 86400 (24 h). |
| **Allow an offer without an EAN** | Pozwala przejść dalej bez EAN, gdy podano markę i numer producenta. | Wyłączone. Zostaw wyłączone, jeśli produkty mają EAN; bez EAN wysłanie jest domyślnie blokowane. |
| **Alternative image base URL** | Podaje inny początek adresu zdjęć, gdy adresy sklepu nie są dostępne dla InPost przez HTTPS. | Puste. Uzupełnij tylko wtedy, gdy adresy zdjęć wymagają poprawy. |
| **Check image availability** | Sprawdza dostępność zdjęć przed wysłaniem oferty. | Wyłączone. Włącz, jeśli chcesz dodatkowo sprawdzać odnośniki do zdjęć. |
| **Default shipping time (days)** | Ustawia domyślny czas wysyłki przekazywany w ofercie. | 2 dni. Zmień, jeśli standardowy czas wysyłki w Twoim sklepie jest inny. |
| **Default VAT rate** | Podaje domyślną stawkę VAT, gdy nie da się jej ustalić z ustawień podatku produktu. | 23%. Sprawdź, czy ta wartość odpowiada produktom i rynkowi sklepu. |
| **Default returns policy** | Dodaje domyślny tekst zasad zwrotów do nowych ofert. | Puste. Wpisz zasady, jeśli mają być przekazywane w ofertach. |
| **Default complaints policy** | Dodaje domyślny tekst zasad reklamacji do nowych ofert. | Puste. Wpisz zasady, jeśli mają być przekazywane w ofertach. |

![Domyślne ustawienia ofert](../img/user-guide/03-02-offer-defaults.png)
*Rys. Pola sekcji Offers; widoczne zaznaczenia mogą różnić się od ustawień domyślnych.*

### InPost prices

Ta sekcja określa, za ile oferty są sprzedawane w InPost. Przy ustawieniach domyślnych cena w InPost jest równa cenie produktu w sklepie.

| Pole | Do czego służy | Domyślnie |
|---|---|---|
| **Base price** | Która cena produktu jest podstawą: **Active price** (z promocją, gdy trwa) albo **Regular price** (bez promocji). Produkt bez ceny regularnej używa ceny aktywnej. | **Active price** |
| **Price change (%)** | Zmiana ceny w procentach, np. `5` = o 5% drożej niż w sklepie, `-5` = o 5% taniej. Od -90 do 500; można wpisać przecinek (`-2,5`). Błędna wartość nie jest zapisywana. | 0 |
| **Rounding** | **To .99** daje końcówkę ,99 w złotówce, w której jest cena (104,50 → 104,99), a pełną kwotę obniża o grosz (110,00 → 109,99). **To whole zloty** zaokrągla do pełnych złotych. | **No rounding** |

Przykład: cena produktu 100,00 zł, **Price change** 10, **Rounding** **To .99** → cena w InPost 109,99 zł.

Po zapisaniu zmiany wtyczka przelicza ceny wszystkich ofert z ceną automatyczną: pierwszą partię od razu, resztę w tle. Do InPost trafiają (zadaniem **Submission of changed offers**) tylko oferty, których cena się zmieniła. Oferty z ceną ręczną się nie zmieniają.

Promocja zaplanowana w WooCommerce zmienia cenę oferty przy starcie i końcu promocji, gdy **Base price** to **Active price**.

Integracje mogą zmienić cenę automatyczną filtrem `inpost_vh_offer_price` (np. wtyczka cen hurtowych).

![Sekcja InPost prices w ustawieniach](../img/user-guide/03-08-inpost-prices.png)

### Product field mapping

To mapowanie wskazuje, z którego pola produktu sklepu pobrać wartość dla każdego z 12 pól oferty. Mapowanie atrybutów przypisanych do kategorii ustawiasz osobno na ekranie **Attribute mapping**.

| Pole | Do czego służy | Domyślnie / zalecenie |
|---|---|---|
| **Name** | Nazwa produktu używana jako nazwa oferty. | **— use the value from WooCommerce —**. Zostaw tę wartość, jeśli nazwa produktu jest zapisana w WooCommerce. |
| **Description** | Opis produktu używany jako opis oferty. | **— use the value from WooCommerce —**. Wybierz inne źródło, jeśli właściwy opis jest zapisany gdzie indziej. |
| **Brand** | Marka produktu przekazywana w ofercie. | **— use the value from WooCommerce —**. Sprawdź kartę produktu; jeśli marka jest w dodatkowym polu, wybierz to pole. |
| **Model** | Model produktu przekazywany w ofercie. | **— use the value from WooCommerce —**. Wybierz własne źródło, jeśli sklep zapisuje model w innym polu. |
| **Super Model** | Dodatkowa informacja o modelu produktu. | **— use the value from WooCommerce —**. Zostaw domyślne, jeśli dane produktu zawierają odpowiednią wartość. |
| **SKU** | Kod produktu sklepu. | **— use the value from WooCommerce —**. Zostaw domyślne, jeśli SKU produktu jest poprawne. |
| **EAN** | Kod EAN/GTIN produktu. | **— use the value from WooCommerce —**. Wybierz to samo pole, w którym sklep zapisuje EAN/GTIN. |
| **Manufacturer number** | Numer producenta przekazywany w ofercie. | **— use the value from WooCommerce —**. Wybierz pole z numerem producenta, jeśli używasz innego niż standardowe. |
| **Width** | Szerokość produktu. | **— use the value from WooCommerce —**. Sprawdź, czy wymiary produktu są uzupełnione. |
| **Height** | Wysokość produktu. | **— use the value from WooCommerce —**. Sprawdź, czy wymiary produktu są uzupełnione. |
| **Length** | Długość produktu. | **— use the value from WooCommerce —**. Sprawdź, czy wymiary produktu są uzupełnione. |
| **Weight** | Waga produktu. | **— use the value from WooCommerce —**. Sprawdź, czy waga produktu jest uzupełniona. |

![Mapowanie pól produktu](../img/user-guide/03-03-product-field-mapping.png)
*Rys. Dla każdego pola oferty możesz wybrać źródło danych z WooCommerce.*

### Manufacturer and GPSR

Dane w tej sekcji są wartościami domyślnymi używanymi przy tworzeniu ofert. Wpisuj tylko informacje, które rzeczywiście dotyczą produktów w sklepie.

| Pole | Do czego służy | Domyślnie / zalecenie |
|---|---|---|
| **Manufacturer name** | Nazwa producenta produktu. | Puste. Wpisz prawdziwego producenta, jeśli ta sama wartość dotyczy ofert w sklepie. |
| **Street** | Ulica adresu producenta. | Puste. Uzupełnij zgodnie z adresem producenta. |
| **Building number** | Numer budynku producenta. | Puste. Uzupełnij zgodnie z adresem producenta. |
| **Unit number** | Numer lokalu producenta. | Puste. Uzupełnij, jeśli dotyczy adresu. |
| **Postal code** | Kod pocztowy producenta. | Puste. Uzupełnij zgodnie z adresem producenta. |
| **City** | Miasto producenta. | Puste. Uzupełnij zgodnie z adresem producenta. |
| **Country code** | Dwuliterowy kod kraju producenta. | **PL**. Zmień, jeśli producent ma inny kraj. |
| **Manufacturer email** | Adres e-mail producenta. | Puste. Uzupełnij tylko prawdziwy adres producenta. |
| **Manufacturer phone** | Telefon producenta w formacie międzynarodowym. | Puste. Uzupełnij prawdziwy numer producenta. |
| **Manufacturer website** | Strona internetowa producenta. | Puste. Uzupełnij prawdziwy adres strony producenta. |
| **Safety information** | Informacje o bezpieczeństwie produktu. | Puste. Dodaj informacje właściwe dla produktów, jeśli mają być stosowane domyślnie. |
| **CE marking** / **Products have CE marking by default** | Oznacza domyślnie produkty jako posiadające oznaczenie CE. | Wyłączone. Włącz tylko, jeśli dotyczy produktów objętych tym ustawieniem. |
| **GPSR exemption** / **Products don't require GPSR data by default** | Oznacza produkty jako niewymagające danych GPSR. | Wyłączone. Dotyczy produktów wprowadzonych do obrotu przed 13 grudnia 2024 roku. |

![Ustawienia producenta i GPSR](../img/user-guide/03-04-manufacturer-gpsr.png)
*Rys. Dane producenta i ustawienia GPSR; wartości kontaktowe na zrzucie są zamazane.*

### Orders

Te pola określają, jak wtyczka tworzy zamówienie WooCommerce po pobraniu go z InPost.

| Pole | Do czego służy | Domyślnie / zalecenie |
|---|---|---|
| **Customers** | Określa, czy połączyć kupującego z istniejącym kontem, utworzyć nowe konto czy użyć zamówienia gościa. | **Link an existing account, otherwise a guest order**. Istniejące konto jest łączone po adresie e-mail, w przeciwnym razie powstaje zamówienie gościa. |
| **Taxes** | Określa sposób zapisania podatku przy imporcie. | **No tax calculation (the marketplace amount takes precedence)**. Stawki sklepu wybieraj tylko wtedy, gdy odpowiadają wyliczeniu marketplace. |
| **Stock levels** / **Reduce stock on order import** | Zmniejsza stan produktu przy imporcie zamówienia. | Włączone. Zostaw włączone, jeśli chcesz aktualizować stany po sprzedaży w marketplace. |


![Ustawienia zamówień](../img/user-guide/03-05-order-settings.png)
*Rys. Pola sekcji Orders.*

### Schedules

Każde zadanie można włączyć lub wyłączyć i ustawić jego częstotliwość. Zadania dobowe uruchamiają się o wybranej godzinie, według strefy czasowej witryny ustawionej w **Settings -> General**.

| Pole | Do czego służy | Domyślnie / zalecenie |
|---|---|---|
| **Daily job start time** | Ustala godzinę zadań ustawionych na raz na dobę. | 02:00. Godzinę licz według strefy czasowej witryny. |
| **Category and attribute sync** / **Enabled** | Włącza synchronizację katalogu kategorii i atrybutów. | Włączone. |
| **Category and attribute sync — frequency** | Ustala częstotliwość synchronizacji kategorii i atrybutów. | Raz na dobę. |
| **Event sync** / **Enabled** | Włącza pobieranie zdarzeń dotyczących ofert i zamówień. | Włączone. |
| **Event sync — frequency** | Ustala częstotliwość pobierania zdarzeń. | Co 5 minut. |
| **Order sync** / **Enabled** | Włącza pobieranie zamówień z InPost. | Włączone. |
| **Order sync — frequency** | Ustala częstotliwość pobierania zamówień. | Co 10 minut. |
| **Submission of changed offers** / **Enabled** | Włącza wysyłanie zmian w ofertach oznaczonych po zmianie produktu. | Włączone. |
| **Submission of changed offers — frequency** | Ustala częstotliwość wysyłania zmian w ofertach. | Co 5 minut. |
| **Command status checks** / **Enabled** | Włącza sprawdzanie wyniku operacji rozpoczętych w InPost. | Włączone. |
| **Command status checks — frequency** | Ustala częstotliwość sprawdzania tych wyników. | Co 3 minuty. |
| **Refreshing the oldest offers** / **Enabled** | Włącza odświeżanie najdłużej nieaktualizowanych ofert. | Włączone. |
| **Refreshing the oldest offers — frequency** | Ustala częstotliwość odświeżania ofert. | Co 5 minut. |
| **Cleanup** / **Enabled** | Włącza okresowe porządkowanie danych integracji. | Włączone. |
| **Cleanup — frequency** | Ustala częstotliwość porządkowania. | Raz na dobę. |
| **Offers per sending batch** | Określa liczbę ofert wysyłanych w jednej partii. | 100. Zostaw wartość domyślną. |
| **Changed offers per run** | Określa liczbę zmienionych ofert obsługiwanych w jednym przebiegu. | 50. Zostaw wartość domyślną. |
| **Categories expanded per batch** | Określa liczbę kategorii rozwijanych podczas jednego pobrania katalogu. | 25. Zostaw wartość domyślną. |
| **Categories per attribute sync batch** | Określa liczbę kategorii uwzględnianych przy pobieraniu atrybutów. | 50. Zostaw wartość domyślną. |
| **Events per page** | Ustala, ile zdarzeń pobierać na stronę. | 200. Zostaw wartość domyślną. |
| **Event pages per run** | Ustala, ile stron zdarzeń pobrać podczas jednego przebiegu. | 5. Zostaw wartość domyślną. |
| **Orders per page** | Ustala, ile zamówień pobierać na stronę. | 30. Zostaw wartość domyślną. |
| **Order pages per run** | Ustala, ile stron zamówień pobrać podczas jednego przebiegu. | 10. Zostaw wartość domyślną. |

Dostępne częstotliwości to: co 3, 5, 10, 15 lub 30 minut, co godzinę, co 6 lub 12 godzin albo raz na dobę. Jeśli zadania nie działają w tle, poproś administratora sklepu o sprawdzenie harmonogramu witryny.

![Harmonogramy zadań](../img/user-guide/03-06-schedules.png)
*Rys. Pola sekcji Schedules. Częstotliwości widoczne na zrzucie mogą różnić się od wartości domyślnych.*

### Diagnostics

| Pole | Do czego służy | Domyślnie / zalecenie |
|---|---|---|
| **Extended logging** | Zapisuje dodatkowe informacje o zapytaniach i odpowiedziach InPost. Ostrzeżenia i błędy są zapisywane niezależnie od tego ustawienia. | Wyłączone. Włącz na czas diagnozowania problemu i sprawdzaj logi w **WooCommerce -> Status -> Logs**. |

![Ustawienie logowania diagnostycznego](../img/user-guide/03-07-diagnostics.png)
*Rys. Pole Extended logging w sekcji Diagnostics; zapisany stan może różnić się od wartości domyślnej.*


## 4. Mapowanie kategorii

Każda oferta w InPost musi mieć kategorię InPost. Mapowanie łączy kategorię produktu w sklepie z kategorią końcową InPost, dzięki czemu wtyczka może przypisać produkt do właściwego miejsca w marketplace. Możesz połączyć jedną kategorię InPost z kilkoma kategoriami sklepu. Produkt należy wtedy do tej kategorii InPost, gdy ma przypisaną co najmniej jedną z powiązanych kategorii sklepu.

### Kiedy możesz rozpocząć mapowanie

Najpierw musi być dostępny katalog kategorii InPost. Jeśli nie został jeszcze zaimportowany, ekran nie pokazuje formularza ani listy mapowań. Gdy połączenie z InPost jest gotowe, zobaczysz informację, że katalog nie został pobrany, oraz przycisk **Go to status and run a sync**. Jeśli katalog jest pusty, a połączenie nie jest skonfigurowane albo API nie odpowiada, zamiast przycisku zobaczysz komunikat o problemie z konfiguracją lub łącznością. Po imporcie lokalny katalog pozostaje dostępny do mapowania, nawet gdy API chwilowo nie odpowiada.

Aby rozpocząć pierwszy import albo odświeżyć katalog:

1. Otwórz **InPost -> Status**.
2. Kliknij **Sync categories**. Pierwszy import może potrwać kilka minut. Postęp sprawdzisz na stronie statusu.
3. Po pobraniu kategorii wtyczka automatycznie rozpocznie synchronizację atrybutów. Pierwsza synchronizacja pobiera atrybuty wszystkich kategorii InPost i trwa dłużej (nawet kilkadziesiąt minut); kolejne odświeżają tylko kategorie zmapowane. Gdy będzie gotowa, wróć do **InPost -> Category mapping**.

Katalog kategorii i atrybutów jest domyślnie odświeżany automatycznie raz na dobę. Częstotliwość i godzinę możesz sprawdzić w **InPost -> Settings -> Schedules**, przy **Category and attribute sync**. Zadanie powinno mieć zaznaczone **Enabled**; godzinę uruchomienia zadań dobowych określa **Daily job start time**.

### Co zawiera ekran

Otwórz **InPost -> Category mapping**. U góry znajdziesz formularz **New mapping**, a niżej listę **Existing mappings**. Jej kolumny to **InPost category**, **Path**, **Store categories**, **Count** i **Status**. **Count** pokazuje liczbę powiązanych kategorii sklepu; **Status** informuje o stanie kategorii InPost. Możesz wyszukać pozycję w **Search**. Przy każdej kategorii dostępne są akcje **Edit**, **Attributes** i **Delete mappings**.

![Lista zapisanych mapowań kategorii](../img/user-guide/04-01-category-mappings.png)
*Rys. Lista powiązań pokazuje ścieżkę kategorii InPost, kategorie sklepu i status.*

### Dodawanie mapowania

1. W formularzu **New mapping** kliknij pole **search for a leaf category…** i wpisz co najmniej dwa znaki nazwy kategorii InPost.
2. Wybierz wynik z właściwą pełną ścieżką. Jeśli wiele kategorii ma tę samą nazwę, ścieżka pozwala odróżnić je od siebie. Wyszukiwarka pokazuje kategorie końcowe, czyli takie bez podkategorii. Gdy nie znasz nazwy, kliknij **Browse tree**, rozwiń drzewo i wybierz kategorię końcową.
3. W polu **Store categories** wybierz jedną lub więcej kategorii produktów WooCommerce. Aby zaznaczyć kilka, użyj Ctrl i kliknij kolejne pozycje. Produkt otrzyma wskazaną kategorię InPost, gdy należy do dowolnej z wybranych kategorii sklepu.
4. Kliknij **Add mapping**.

Po zapisaniu zobaczysz komunikat o wyniku, a powiązanie pojawi się na liście. Wtyczka zleci też pobranie atrybutów dla tej kategorii InPost. Może minąć kilka minut, zanim pojawi się ona na ekranie **Attribute mapping**.

![Formularz mapowania z wynikami wyszukiwania](../img/user-guide/04-02-category-search-results.png)
*Rys. Wyniki wyszukiwania zawierają pełne ścieżki do kategorii końcowych.*

![Drzewo kategorii InPost](../img/user-guide/04-03-drzewo-kategorii-inpost.png)
*Rys. Kliknij **Browse tree**, aby rozwinąć drzewo i wybrać kategorię końcową.*


> **Ważne:** Mapować możesz tylko kategorie końcowe InPost. Nie wybieraj kategorii nadrzędnej, która ma podkategorie.

### Edycja i usuwanie

#### Zmiana powiązania

1. Na liście **Existing mappings** znajdź kategorię InPost i kliknij **Edit**.
2. Zmień zaznaczenie w polu **Store categories**. Lista zawiera aktualnie zapisane wybory.
3. Kliknij **Save mapping**. Zapisany zestaw kategorii sklepu zastąpi poprzedni. Odznaczona kategoria sklepu przestanie prowadzić do tej kategorii InPost.

Jeśli chcesz przypisać te kategorie sklepu do innej kategorii InPost, najpierw kliknij **Delete mappings** przy dotychczasowym powiązaniu, potwierdź usunięcie, a potem dodaj nowe mapowanie. Sam wybór innej kategorii InPost w edytorze nie usuwa poprzedniego powiązania.

Możesz powiązać z jedną kategorią InPost więcej niż jedną kategorię sklepu.

#### Usunięcie powiązania

- Aby odłączyć jedną kategorię sklepu, kliknij **Edit**, odznacz ją w **Store categories**, pozostaw pozostałe wybory i kliknij **Save mapping**.
- Aby usunąć wszystkie powiązania danej kategorii InPost, kliknij przy niej **Delete mappings** i potwierdź w oknie przeglądarki. Wtyczka usuwa powiązania z kategoriami sklepu. Sama kategoria InPost pozostaje w katalogu.

### Jak mapowanie wpływa na produkty i oferty

Gdy produkt należy do zmapowanej kategorii sklepu, wtyczka może przypisać jego ofercie powiązaną kategorię InPost. Jeśli produkt należy do kilku zmapowanych kategorii sklepu, w pierwszej kolejności używana jest najbardziej szczegółowa kategoria sklepu. Gdy dla produktu dostępnych jest kilka kategorii InPost, możesz wybrać właściwą w polu **InPost category** w formularzu oferty.

Produkt bez żadnej pasującej kategorii sklepu nie otrzyma kategorii InPost. Oferta bez przypisanej kategorii nie przejdzie walidacji i nie zostanie opublikowana. Jeśli oferta jest już utworzona, przy polu **InPost category** zobaczysz informację o braku mapowania i link **Map categories**. Dodaj mapowanie, a potem wróć do oferty.

> **Uwaga:** Zmiana **InPost category** w formularzu oferty dotyczy tej oferty. Nie tworzy ani nie aktualizuje mapowania dla innych produktów. Aby używać tej kategorii ponownie, dodaj powiązanie w **InPost -> Category mapping**.


> **Uwaga:** Nie mapuj automatycznie domyślnej kategorii sklepu używanej dla produktów bez kategorii, jeśli nie chcesz kierować tych produktów do jednej kategorii InPost. Na liście **Store categories** widzisz ją tak jak pozostałe kategorie, a wtyczka nie wyklucza jej z mapowania.


## 5. Mapowanie atrybutów

Atrybuty InPost to parametry wymagane albo dodatkowe dla konkretnej kategorii marketplace, na przykład materiał, kolor lub pojemność. Wtyczka pobiera ich listę z katalogu InPost. Mapowanie wskazuje, z którego pola produktu WooCommerce pobrać wartość danego atrybutu.

### Lista kategorii i braki

Otwórz **InPost -> Attribute mapping**. Tabela pokazuje kolumny **Category**, **Attributes**, **Required**, **Mapped** i **Status**. Kategorie z największą liczbą niezmapowanych wymaganych atrybutów są na górze. Status z liczbą, na przykład **4 MISSING**, oznacza, że brakuje mapowania czterech wymaganych atrybutów; **COMPLETE** oznacza, że wszystkie wymagane atrybuty tej kategorii mają wskazane źródło.

Możesz zawęzić listę polem **search categories…** albo zaznaczyć **only with missing required attributes** i kliknąć **Filter**. Kliknij nazwę kategorii, aby otworzyć jej mapowania.

![Lista kategorii uporządkowana według brakujących wymaganych atrybutów](../img/user-guide/05-01-attribute-category-list.png)
*Rys. Najpierw widzisz kategorie z największą liczbą brakujących mapowań wymaganych.*

> **Uwaga:** Status **COMPLETE** potwierdza, że wskazano źródło dla każdego wymaganego atrybutu. Nie gwarantuje, że każdy produkt ma w tym źródle wpisaną wartość. Brak wartości produktu może nadal blokować jego ofertę.

Jeśli lista nie zawiera kategorii z atrybutami, strona wyświetli informację o synchronizacji. Synchronizacja katalogu kategorii automatycznie uruchamia synchronizację atrybutów. Po zapisaniu nowego mapowania kategorii jej atrybuty są pobierane osobno; odczekaj kilka minut i odśwież **Attribute mapping**. W razie potrzeby na **InPost -> Status** kliknij **Sync attributes**.

### Edycja mapowań

W edytorze kategorii każda tabela zawiera:

| Kolumna | Co oznacza |
|---|---|
| **InPost attribute** | Nazwa parametru wymagającego wartości w tej kategorii. Pod nazwą może być opis albo informacja o dozwolonych wartościach. |
| **Type** | Rodzaj danych oczekiwany przez InPost oraz dozwolona liczba wartości. |
| **Required** | **YES** oznacza, że atrybut jest wymagany; `no` oznacza, że jest opcjonalny. |
| **WooCommerce product field** | Źródło wartości w danych produktu sklepu. Wybierz **— not mapped —**, aby usunąć mapowanie. |

![Edytor atrybutów dla jednej kategorii InPost](../img/user-guide/05-02-attribute-mapping-editor.png)
*Rys. Edytor pokazuje wymagane atrybuty kategorii i pole produktu, z którego pobierana jest wartość.*

Dostępne źródła w polu **WooCommerce product field** zależą od danych sklepu:

| Grupa w polu | Dostępne źródła |
|---|---|
| **Product fields** | **Name**, **SKU**, **GTIN/EAN (WooCommerce field)**, **Description**, **Short description**, **Price**, **Weight**, **Length**, **Width**, **Height**, **Stock quantity**, **Slug**. |
| **Global attributes** | Atrybuty globalne utworzone w WooCommerce, dostępne jako cechy produktu w tym sklepie, na przykład kolor lub rozmiar. Jeśli produkt ma kilka wartości, wtyczka może przekazać kilka wartości. |
| **Known custom fields** | **EAN (_ean)**, **GTIN (_gtin)**, **GTIN (Product GTIN plugin)**, **EAN (Barcodes plugin)**, **Bundle (_woosb_ids)**, **Manufacturer (_manufacturer)**, **Brand (_brand)**, **Manufacturer number (_mpn)**. |

Mapowanie odczytuje wartość z produktu. Nie ustawisz tu stałej wartości. Jeśli w sklepie nie ma pola odpowiadającego atrybutowi, zostaw **— not mapped —** i uzupełnij wartość w formularzu oferty. Jeśli pole istnieje, ale konkretny produkt nie ma w nim wartości, możesz pozostawić mapowanie i uzupełnić brak w ofercie; walidacja zgłosi brak. Jeśli atrybut przyjmuje tylko jedną wartość, a źródło produktu zawiera ich kilka, wtyczka przekaże pierwszą.

Aby zapisać mapowanie:

1. Otwórz kategorię z listy i znajdź wymagany atrybut.
2. W wierszu tego atrybutu wybierz odpowiednie pole w **WooCommerce product field**. Dopasuj źródło do znaczenia atrybutu i rodzaju wartości widocznego w **Type**.
3. Powtórz dla pozostałych atrybutów, które możesz pobrać z produktu.
4. Kliknij **Save mapping**. Po zapisaniu wrócisz do edytora tej kategorii.

### Wartości słownikowe

Niektóre atrybuty mają listę dozwolonych wartości. Jeśli InPost udostępnia słownik, pod nazwą atrybutu zobaczysz wskazówkę zaczynającą się od **Dictionary values:**, z przykładami pozycji i liczbą opcji.

Wtyczka szuka dla wartości z produktu pozycji słownika w tej kolejności:

1. mapowanie ustawione ręcznie na ekranie wartości (poniżej),
2. etykieta słownika – bez rozróżniania wielkości liter, spacji na początku, końcu i podwójnych spacji, a w drugiej kolejności także bez polskich znaków (`zolty` = `Żółty`),
3. identyfikator pozycji słownika.

Wartość bez odpowiednika **nie jest wysyłana** do InPost. Walidacja oferty pokazuje ją z nazwą atrybutu: dla atrybutu wymaganego to błąd blokujący wysyłkę, dla opcjonalnego ostrzeżenie. Pozycje słownika wyłączone przez InPost nie są proponowane ani wysyłane.

#### Mapowanie wartości na słownik

Przy zmapowanym atrybucie słownikowym jest link **Map values to the dictionary** z liczbą dopasowanych wartości, np. **12/15 matched**. Na ekranie wartości:

- lista zawiera wartości pola sklepu (termy atrybutu globalnego, wartości atrybutu własnego lub pola meta, do 500) oraz wartości zmapowane wcześniej,
- kolumna **Match** pokazuje stan: **automatic** (z dopasowaną etykietą), **set manually** albo **no match**,
- **Show unmatched only** zostawia tylko wartości bez odpowiednika,
- w kolumnie **InPost dictionary option** wybierz pozycję słownika; **— automatic —** usuwa mapowanie ręczne,
- w pustych wierszach możesz wpisać inne wartości, np. dla pól produktu (nazwa, SKU), których nie da się wypisać.

Kliknij **Save value mapping**. Mapowanie dotyczy tego atrybutu InPost we wszystkich kategoriach i jest używane przy najbliższej wysyłce oferty. Oferty odrzucone wcześniej wyślij ponownie.

Przykład: w sklepie kolory mają nazwy `granat` i `ecru`, a słownik InPost atrybutu **Kolor** zna pozycje **Granatowy** i **Kremowy**. Etykiety się nie zgadzają, więc w kolumnie **Match** obie wartości mają stan **no match**. Wybierz dla `granat` pozycję **Granatowy**, dla `ecru` pozycję **Kremowy** i zapisz. Licznik przy atrybucie zmieni się np. z **13/15 matched** na **15/15 matched**, a przy najbliższej wysyłce oferty te kolory trafią do InPost.

#### Wartości z produktu a wartości ustawione w ofercie

Wartości atrybutów pobrane z produktu przy tworzeniu oferty są aktualizowane po każdej zmianie produktu. Wartość zmieniona w formularzu oferty jest zapisywana na stałe i zmiany produktu jej nie nadpisują. Oferty utworzone przed tą aktualizacją wtyczki zachowują zapisane wartości jako ustawione na stałe.

### Kopiowanie mapowania z innej kategorii

Jeśli inna kategoria ma już mapowania, w edytorze znajdziesz sekcję **Copy mapping from another category**. Skopiujesz w niej wspólne atrybuty: ten sam atrybut InPost albo atrybut o tej samej nazwie i typie (InPost może mieć w każdej kategorii osobny atrybut o tej samej nazwie). Atrybut, którego nazwa powtarza się w kategorii źródłowej, nie zostanie skopiowany po nazwie.

1. W sekcji **Copy mapping from another category** wybierz kategorię źródłową z listy. Przy nazwie zobaczysz liczbę jej zmapowanych atrybutów.
2. Domyślnie istniejące mapowania w edytowanej kategorii pozostają bez zmian. Zaznacz **overwrite existing** tylko wtedy, gdy chcesz zastąpić także te wspólne mapowania, które już mają źródło.
3. Kliknij **Copy**. Kopiowanie zapisuje wspólne mapowania od razu, bez dodatkowego kroku. Komunikat pokaże liczbę skopiowanych i pominiętych pozycji.

Wybór kategorii źródłowej nie przenosi atrybutów, których nie ma w obu kategoriach, ani wartości wpisanych w poszczególnych ofertach.

### Wpływ na ofertę i walidację

Przy tworzeniu oferty wtyczka pobiera wartości zmapowanych atrybutów z produktu. Przy walidacji i wysyłce używa wartości z produktu dla pustych atrybutów oferty; wartość już wpisana w ofercie ma pierwszeństwo. Atrybuty wymagane bez mapowania blokują publikację. Tak samo blokuje ją zmapowany atrybut, dla którego produkt nie ma wartości.

Jeśli nie masz odpowiedniego źródła w produkcie:

1. Otwórz daną ofertę do edycji.
2. Przejdź do sekcji **Category attributes**.
3. W polu wymaganego atrybutu wpisz wartość. Jeśli pojawi się lista dozwolonych wartości, wybierz pozycję z tej listy.
4. Kliknij **Save**, aby zapisać zmianę. Przed publikacją sprawdź sekcję walidacji nad formularzem; jeśli nie ma już blokad, możesz użyć **Save and send to InPost**.


## 6. Wystawianie produktów na InPost

### Przygotuj dane produktu

Przed wystawieniem otwórz **Products -> All Products** i kliknij **Edit** przy produkcie. Dane wprowadź na karcie produktu:

| Dane | Gdzie je wpisujesz |
|---|---|
| SKU i EAN/GTIN | W **Product data -> Inventory**. Wpisz EAN w **GTIN, UPC, EAN, or ISBN**. Jeżeli sklep przechowuje kod w innym polu, wybierz to pole jako źródło **EAN** w **InPost -> Settings -> Product field mapping**. |
| Marka | Wybierz markę w polu **Brands**, jeśli widzisz je na karcie. Jeśli marka jest zapisana w innym polu, ustaw to źródło dla **Brand** w **InPost -> Settings -> Product field mapping**. |
| Numer producenta | Wpisz go w używanym przez sklep polu produktu i wybierz to pole dla **Manufacturer number** w **InPost -> Settings -> Product field mapping**. Jeśli nie masz takiego pola, uzupełnij **Manufacturer number** w formularzu oferty. |
| Waga i wymiary | W **Product data -> Shipping** uzupełnij **Weight** oraz **Dimensions**. Jednostki widoczne przy polach wynikają z ustawień sklepu. Wtyczka przelicza je na jednostki wymagane przez InPost. |

WooCommerce może pokazywać kod GTIN/EAN i markę w różnych miejscach zależnie od używanych pól i rozszerzeń. Jeśli nie widzisz **GTIN, UPC, EAN, or ISBN** albo **Brands**, sprawdź, gdzie sklep zapisuje te dane, i wskaż właściwe źródło w **Product field mapping**. Wymagane atrybuty kategorii ustaw osobno w **InPost -> Attribute mapping**.

![Pole GTIN, UPC, EAN, or ISBN na karcie produktu](../img/user-guide/06-03-karta-produktu-gtin.png)
*Rys. Kod EAN/GTIN wpisujesz w sekcji **Inventory** karty produktu.*

![Pole Brands na karcie produktu](../img/user-guide/06-04-karta-produktu-marka.png)
*Rys. Pole **Brands** pozwala przypisać produkt do marki dostępnej w sklepie.*

![Waga i wymiary w sekcji Shipping karty produktu](../img/user-guide/06-05-karta-produktu-wymiary.png)
*Rys. Wpisz wagę i wymiary w jednostkach widocznych przy polach w sekcji **Shipping**.*


### Wystawienie jednego produktu lub kilku produktów

1. Otwórz **Products -> All Products**.
2. Zaznacz pole wyboru przy każdym produkcie, który chcesz przygotować do wystawienia. Możesz zaznaczyć jeden produkt albo kilka.
3. Z listy **Bulk actions** wybierz **List on InPost**, a następnie kliknij **Apply**.
4. Na ekranie **List products on InPost** sprawdź podsumowanie, kategorię, stan i uwagi przy każdym produkcie. Ten ekran jest tylko podglądem, na tym etapie żadna oferta nie jest tworzona ani wysyłana.

![Lista produktów z wybraną akcją List on InPost](../img/user-guide/06-01-products-bulk-action.png)
*Rys. Zaznaczone produkty i wybrana akcja List on InPost.*

### Jak czytać podgląd

| Stan | Co się stanie po potwierdzeniu |
|---|---|
| **Ready** | Produkt nie ma problemu wykrytego przez podgląd. Powstanie oferta robocza, nie oferta opublikowana. |
| **With warnings** | Oferta robocza może powstać, ale przed wysłaniem trzeba poprawić wskazane braki. |
| **Blocked** | Produkt zostanie pominięty. Przeczytaj uwagi i popraw przyczynę przed ponowną próbą. |

Podgląd pokazuje podsumowanie liczby produktów w każdym stanie i wiersz z nazwą produktu, kategorią InPost oraz uwagami. Zablokowany produkt nie jest uwzględniany w przycisku tworzenia ofert. Jeśli wszystkie produkty są zablokowane, przycisku tworzenia nie zobaczysz.

![Podgląd wyników sprawdzenia produktów](../img/user-guide/06-02-listing-preview.png)
*Rys. Podgląd pokazuje wynik i powód blokady dla każdego produktu.*
> **Uwaga:** Ten przykład pokazuje tylko zablokowane produkty, dlatego nie ma na nim przycisku tworzenia. Jeśli co najmniej jeden produkt ma stan **Ready** lub **With warnings**, pojawi się przycisk potwierdzający utworzenie ofert roboczych. Liczba na przycisku obejmuje produkty z tych dwóch stanów, nie **Blocked**.


Jeśli chcesz kontynuować, kliknij przycisk **Create a draft offer for 1 product** albo, dla większej liczby produktów, **Create draft offers for N products**. Liczba na przycisku odpowiada produktom, które mogą przejść dalej. Potwierdzenie tworzy oferty robocze, nie wysyła ich do InPost.

Po potwierdzeniu oferty są przygotowywane w tle, partiami po 20 produktów. Po chwili sprawdź **InPost -> Offers**. Nowe pozycje pojawią się na liście jako robocze. Podgląd **Ready** nie oznacza, że oferta jest gotowa do sprzedaży, to tylko wynik wstępnego sprawdzenia.

Przy zaznaczeniu produktu z wariantami każdy opublikowany wariant jest pokazywany osobno. Jeśli produkt nie ma opublikowanych wariantów, podgląd wyjaśni, dlaczego nie można go wystawić. Produkt, który ma już ofertę InPost, również zostanie zablokowany.

Pojedynczy produkt wystawiasz tak samo: zaznacz na liście tylko ten produkt i wykonaj powyższe kroki.

> **Uwaga:** Na jednym podglądzie sprawdzanych jest maksymalnie 300 produktów. Jeśli zaznaczysz więcej, ekran wskaże, że pokazuje tylko pierwszą część. Pozostałe produkty wystaw w osobnej partii.

### Podpowiedź kategorii InPost

Przy produkcie zablokowanym z powodu braku mapowania kategorii w kolumnie **InPost category** zobaczysz przycisk **Suggest a category**. Użyj go, aby sprawdzić, czy InPost rozpoznaje produkt.

1. W wierszu zablokowanego produktu kliknij **Suggest a category**.
2. Wtyczka pyta InPost o produkt po jego EAN, a gdy produkt nie ma EAN, po nazwie. Wyszukiwanie po nazwie działa, gdy w **InPost -> Settings -> Offers** zaznaczono **Hints by name**.
3. Jeśli InPost rozpozna produkt, zobaczysz nazwę i ścieżkę proponowanej kategorii InPost, a czasem także liczbę wartości atrybutów znanych InPost (**+ N attribute values from InPost**).
4. Kliknij **Map this category**, aby otworzyć ekran **InPost -> Category mapping** i ustawić mapowanie kategorii sklepu. Podpowiedź sama niczego nie mapuje.

Jeśli InPost nie zna produktu, zobaczysz komunikat **InPost does not know this product — no suggestions.** Wtedy wybierz kategorię ręcznie w **InPost -> Category mapping** (rozdział 4).

### Uzupełnianie z katalogu InPost

Wtyczka może uzupełniać kategorię, pola i atrybuty nowych ofert danymi z katalogu InPost (po EAN albo nazwie produktu). Opis tej funkcji znajdziesz w części III: [Uzupełnianie ofert z katalogu InPost](#uzupełnianie-ofert-z-katalogu-inpost).

### Co produkt musi spełniać

Podgląd jest wstępny i nie sprawdza wszystkich warunków wysyłki. Panel walidacji na formularzu oferty wykonuje dokładniejsze sprawdzenie.

| Dane produktu | Wynik w podglądzie | Warunek przed wysłaniem |
|---|---|---|
| Kategoria sklepu | Brak mapowania kategorii InPost blokuje produkt. | Wybierz mapowanie kategorii sklepu na kategorię InPost albo kategorię dostępną na formularzu oferty. |
| Istniejąca oferta lub produkt z wariantami | Istniejąca oferta blokuje produkt. Produkt nadrzędny z wariantami jest zastępowany jego opublikowanymi wariantami. | Każdy wariant wystawiaj jako osobną ofertę. |
| EAN / GTIN | Brak lub niepoprawny kod jest pokazany jako ostrzeżenie. | Kod musi mieć poprawną cyfrę kontrolną. Brak EAN blokuje wysyłkę, chyba że w **InPost -> Settings -> Offers** włączono **Allow an offer without an EAN** i podano markę oraz numer producenta. Wtedy brak EAN nadal może skutkować odrzuceniem przez InPost. |
| Cena | Brak ceny lub cena równa zero jest ostrzeżeniem. | Cena musi być większa od zera. |
| Stan magazynowy | Podgląd nie ocenia stanu magazynowego. | Wartość musi być liczbą równą zero lub większą. Stan zero oznacza ofertę wyprzedaną. |
| Zdjęcia | Brak zdjęć jest ostrzeżeniem. | Musi być co najmniej jedno zdjęcie możliwe do pobrania przez InPost. Adres zdjęcia powinien działać przez HTTPS i być dostępny z internetu. |
| Atrybuty kategorii | Brak mapowania wymaganych atrybutów jest ostrzeżeniem. | Uzupełnij wymagane wartości. Brak wymaganej wartości blokuje wysyłkę. |
| Wymiary i waga | Brakujące wartości są ostrzeżeniem. | Są opcjonalne, ale zalecane. Niektóre kategorie InPost mogą odrzucić ofertę bez nich. |

W formularzu oferty przed wysłaniem wymagane są także nazwa, marka i opis. Opis krótszy niż 100 znaków jest ostrzeżeniem. Jeśli GPSR dotyczy produktu, wymagane są dane producenta, w tym nazwa i co najmniej jeden sposób kontaktu, e-mail albo telefon.


## 7. Edycja oferty

### Otwórz formularz oferty

1. Otwórz **InPost -> Offers**.
2. Przy wybranej pozycji kliknij **Edit**.
3. Na górze sprawdź status, identyfikator oferty w InPost i nazwę powiązanego produktu.
4. Przeczytaj panel walidacji nad formularzem. Panel pokazuje również powody odrzucenia zwrócone przez InPost, w grupie **Blocks submission**, z przedrostkiem "InPost:".

![Górna część formularza oferty i panel walidacji](../img/user-guide/07-01-offer-validation.png)
*Rys. Panel walidacji znajduje się nad formularzem i statusem oferty.*

### Sekcje formularza

| Sekcja | Co tu sprawdzisz lub uzupełnisz |
|---|---|
| **Offer settings** | Wybierz **InPost category**, sprawdź pole **Draft** i opcję **Do not send this offer automatically**, ustaw **Shipping time (days)**. Kategorie na liście wynikają z mapowania kategorii sklepu powiązanego produktu. |
| **Product data** | Sprawdź **Name**, **Brand**, **Model**, **Super Model**, **SKU**, **EAN**, **Manufacturer number**, **Description** i **Dimensions**. Wymiary wpisuj w jednostkach **width (mm)**, **height (mm)**, **length (mm)** i **weight (g)**. Wartości początkowe pochodzą z produktu sklepu. |
| **Category attributes** | Uzupełnij atrybuty wymagane przez wybraną kategorię. Wartości ze zmapowanych pól produktu są wstawiane automatycznie, pozostałe możesz uzupełnić tutaj. Atrybuty obowiązkowe mają oznaczenie gwiazdką. |
| **After-sales policies** | Podaj zasady **Returns** i **Complaints**. Nowe oferty mogą dostać wartości domyślne z ustawień. |
| **Manuals** | Dodawaj wiersze za pomocą **Add manual**. Każdy wiersz zawiera **Title** i **URL**. **Delete** usuwa dany wiersz. Puste wiersze są pomijane, kolejność pozostałych zostaje zachowana. |
| **Manufacturer** | Podaj dane producenta: **Name**, **Street**, **Building number**, **Unit number**, **Postal code**, **City**, **Country code**, **Email**, **Phone** i **Website**. |
| **GPSR** | Uzupełnij **Safety information**, **Batch number** i **CE marking**, jeśli dotyczą produktu. Zaznacz **Exempt from GPSR** tylko dla produktu, który jest wyłączony z tego obowiązku. Formularz wskazuje, że dotyczy to produktów wprowadzonych do obrotu przed 13.12.2024. |
| **Images** | Sprawdź zdjęcia pobierane z galerii produktu. InPost pobiera pliki z podanych adresów, dlatego zdjęcia muszą być dostępne z internetu przez HTTPS. |

![Pola danych produktu w formularzu oferty](../img/user-guide/07-02-product-data.png)
*Rys. Dane produktu, kod EAN, opis i jednostki wymiarów.*

![Pola instrukcji w formularzu oferty](../img/user-guide/07-03-manuals.png)
*Rys. Sekcja Manuals z polami tytułu i adresu URL.*

Cena, stawka VAT i stan magazynowy są widoczne w **Product data**. Stan magazynowy pochodzi z produktu sklepu i jest aktualizowany automatycznie.

W polu **InPost price** wybierasz rodzaj ceny:

- **Automatic** – cena produktu ze zmianą % i zaokrągleniem z **Settings -> InPost prices**, aktualizowana po każdej zmianie ceny produktu.
- **Manual (gross)** – kwota wpisana ręcznie, np. `49,99`. Jest wysyłana bez zmian: zmiany ceny w sklepie ani ustawienia cen jej nie zmieniają. Aby wrócić do ceny wyliczanej, zaznacz **Automatic** i zapisz.

Pod polem widać aktualną cenę oferty i cenę w sklepie. Zmieniona cena oferty już wystawionej w InPost jest wysyłana przez zadanie **Submission of changed offers**; **Save and send to InPost** wysyła ją od razu. Na liście ofert cena ręczna ma znacznik **manual**, a pod ceną widać cenę w sklepie, gdy jest inna.

### Zmiana kategorii InPost

Lista **InPost category** podpowiada kategorie wynikające z mapowania kategorii sklepu. Aby przenieść ofertę do dowolnej innej aktywnej kategorii końcowej InPost, kliknij **Change category…**:

1. Wpisz co najmniej 2 znaki nazwy kategorii i wybierz ją z wyników (widać pełną ścieżkę).
2. Sprawdź podgląd: atrybuty **zachowane** (ten sam atrybut albo atrybut o tej samej nazwie i typie w nowej kategorii), **usuwane** (nowa kategoria ich nie ma) i **nowe**; wymagane nowe atrybuty bez wartości są wypisane osobno.
3. Opcjonalnie zaznacz **Also apply to the other variations of this product** (przenosi oferty wszystkich wariantów) i **Link the product's store category to the new InPost category** (dopisuje najbardziej szczegółową kategorię sklepu produktu do mapowania nowej kategorii).
4. Kliknij **Save** albo **Save and send to InPost**. Dopiero wtedy kategoria się zmienia.

Wartości ustawione w ofercie przechodzą do pasujących atrybutów nowej kategorii, a wartości z produktu są pobierane według mapowania nowej kategorii. Do InPost trafiają tylko atrybuty nowej kategorii. Oferta już wystawiona jest wysyłana ponownie przez zadanie **Submission of changed offers**. Gdy nowa kategoria nie ma jeszcze pobranych atrybutów, wtyczka pobiera je z InPost przy podglądzie.

Kategorii nie można zmienić, gdy oferta jest tworzona w InPost albo czeka na weryfikację InPost. Oferta odrzucona w weryfikacji (np. `CATEGORY_INCORRECT`) może zmienić kategorię. Każda zmiana jest zapisywana w logu wtyczki (oferta, kategoria stara i nowa, użytkownik).

![Zmiana kategorii InPost z podglądem atrybutów](../img/user-guide/07-04-zmiana-kategorii.png)

Przykład: oferta kubka trafiła do kategorii **Kawa mielona**. Kliknij **Change category…**, wpisz `kubki` i wybierz **Dom i ogród › Wyposażenie › Zastawa stołowa › Kubki**. Podgląd pokaże atrybuty kawy, które zostaną usunięte (np. **Stopień zmielenia**), i nowe atrybuty kategorii kubków (np. **Pojemność**, **Materiał wykonania**). Zaznacz **Link the product's store category to the new InPost category**, jeśli inne produkty z tej kategorii sklepu też są kubkami, uzupełnij wymagane atrybuty i kliknij **Save**.

### Jak czytać walidację

| Pozycja | Co oznacza |
|---|---|
| **Blocks submission** | Zawiera błędy, które uniemożliwiają wysłanie. Popraw wskazane pola i zapisz ofertę ponownie. |
| **Warnings** | To uwagi do poprawy. Same ostrzeżenia nie blokują wysłania, ale InPost może odrzucić lub nie opublikować ofertę. |
| **The offer passes pre-validation.** | Wstępne sprawdzenie nie znalazło błędu ani ostrzeżenia. InPost nadal może zwrócić własny powód odrzucenia. |

Najważniejsze reguły przed wysłaniem:

- **InPost category**, **Name**, **Brand** i **Description** są wymagane. Brak opisu blokuje wysłanie, a opis krótszy niż 100 znaków wyświetla ostrzeżenie.
- **EAN** musi być poprawnym kodem GTIN z właściwą cyfrą kontrolną. Bez EAN wysłanie jest domyślnie zablokowane. W **InPost -> Settings -> Offers** możesz włączyć **Allow an offer without an EAN**. Ta opcja zmienia brak EAN w ostrzeżenie tylko wtedy, gdy podano markę i numer producenta. InPost nadal może odrzucić taką ofertę. Niepoprawna cyfra kontrolna zawsze blokuje wysłanie.
- Cena musi być większa od zera. Stan magazynowy nie może być ujemny. Stan równy zero wyświetla ostrzeżenie i oznacza ofertę jako wyprzedaną.
- Musi być co najmniej jedno zdjęcie, które można wysłać. Jeśli żadne zdjęcie nie może być pobrane, walidacja blokuje wysłanie. Problemy z pojedynczym zdjęciem są ostrzeżeniem, gdy inne zdjęcie można wysłać.
- Wszystkie wymagane atrybuty wybranej kategorii muszą mieć wartości. Jeśli atrybut jest zmapowany, ale produkt nie ma wartości w tym polu, uzupełnij produkt lub wpisz wartość w formularzu.
- Wymiary i waga są opcjonalne, ale zalecane. Ich brak wyświetla ostrzeżenie, ponieważ niektóre kategorie InPost mogą wymagać tych danych.
- Jeśli produkt nie jest wyłączony z GPSR, podaj nazwę producenta oraz co najmniej jeden kontakt, **Email** albo **Phone**. Brakujący fragment adresu producenta jest ostrzeżeniem. Błędny adres e-mail, telefon w niepoprawnym formacie lub nieprawidłowy kod kraju blokuje wysłanie.
- Instrukcje są opcjonalne. Jeśli dodasz wiersz, podaj oba pola: **Title** o długości 5-255 znaków oraz **URL** o długości 9-2048 znaków zaczynający się od http:// lub https://. Możesz dodać maksymalnie 20 instrukcji. Pusty wiersz zostanie pominięty.
- Brak **SKU** jest ostrzeżeniem. Wartość pomaga dopasować zamówienia z marketplace do produktów sklepu.

### Zapisz albo zapisz i wyślij

1. Wprowadź zmiany w odpowiednich sekcjach.
2. Kliknij **Save**, aby zapisać dane i odświeżyć walidację. Ten przycisk nie wysyła oferty do InPost. Po zapisie zobaczysz komunikat, że oferta została zapisana, ale nie wysłana.
3. Jeśli panel zawiera błędy, popraw je. Możesz zapisać ofertę z błędami, ale wysłanie będzie zablokowane.
4. Gdy chcesz wysłać ofertę, kliknij **Save and send to InPost**. Formularz zapisze zmiany, sprawdzi je ponownie i wyśle ofertę, jeśli nie ma błędów. Ostrzeżenia nie blokują wysłania.
5. Jeśli **Draft** jest zaznaczone, automatyczna synchronizacja pomija tę ofertę. Jawne wysłanie przez **Save and send to InPost** albo **Send** na liście ofert usuwa oznaczenie robocze, jeśli walidacja pozwala wysłać ofertę.

### Co zobaczysz po wysłaniu

Przy nowej ofercie InPost przetwarza zgłoszenie asynchronicznie. Formularz może najpierw pokazać status **Sent** albo **Processing**, a po sprawdzeniu przez InPost status końcowy. Odśwież **InPost -> Offers**, jeśli status nie zmienił się od razu. Odznaka **COMMAND: SUCCESS** opisuje wynik przetwarzania zgłoszenia, to nie jest status oferty.

Przepływ nowej oferty wygląda tak: **DRAFT** -> **SENT** -> **CREATED** -> **PUBLISHED**. Po wysłaniu InPost może przez pewien czas przetwarzać polecenie. W tym czasie oferta może mieć status **Processing**, a w kolumnie **Command** zobaczysz **PENDING**. Status polecenia nie zastępuje statusu oferty.


Na formularzu status może być pokazany wielkimi literami, na przykład **PUBLISHED**. W filtrze listy ofert te same statusy mają nazwy:

| Status | Znaczenie |
|---|---|
| **Draft** | Oferta robocza, pomijana przez automatyczną synchronizację. |
| **Sent** | Zgłoszenie wysłano i oczekuje na wynik przetwarzania. |
| **Processing** | InPost przetwarza ofertę. |
| **Created** | Oferta została utworzona, ale nie jest jeszcze opublikowana. |
| **Published**, **Active**, **Updated**, **Reopened** | Oferta jest opublikowana, aktywna, zaktualizowana albo wznowiona. |
| **Sold out**, **Closed**, **Expired** | Oferta nie jest obecnie dostępna do sprzedaży. |
| **Rejected**, **Validation error**, **Not created** | Wystąpił problem z odrzuceniem, walidacją albo utworzeniem. Sprawdź panel walidacji i powód pod statusem na liście ofert. |

### Zmiany produktu w sklepie

W ustawieniach **InPost -> Settings -> Offers -> Automatic sync** sprawdź opcję **Mark offers for submission after a product change**. Po jej włączeniu wtyczka wykrywa zmiany ceny, stanu magazynowego, stawki podatku i zdjęć produktu, a oferty nieoznaczone jako **Draft** oznacza do synchronizacji w tle. Cena i stan są ponownie pobierane z produktu, a aktualne zdjęcia są uwzględniane przy wysyłaniu. Oferty robocze nie są automatycznie wysyłane.

| Zmieniasz | Gdzie w WooCommerce | Kiedy zmiana trafia do InPost |
|---|---|---|
| Cenę | **Product data -> General -> Regular price** lub **Sale price**. | Po zapisaniu zmiany, jeśli włączono **Automatic sync** i **Mark offers for submission after a product change**. Zadanie **Submission of changed offers** działa domyślnie co 5 minut. |
| Stan magazynowy | **Product data -> Inventory**. Sprawdź zarządzanie stanem i wartość lub status produktu. | Po zapisaniu zmiany. Wysyłka odbywa się w ramach **Submission of changed offers**, domyślnie co 5 minut. |
| Dane podatkowe | **Product data -> General -> Tax status** i **Tax class**. | Zapisana zmiana podatku produktu jest uwzględniana przez automatyczną synchronizację. Sprawdź wynik po następnym przebiegu zadania. |
| Zdjęcia | **Product image** i **Product gallery**. | Po zapisaniu zmiany zdjęcia oferta jest oznaczana do wysłania i trafia do kolejki **Submission of changed offers**. |
| Nazwę, opis, markę, EAN, numer producenta albo atrybut kategorii | Odpowiednie pole w formularzu oferty. | Sama zmiana produktu nie uruchamia automatycznej wysyłki tych danych. Otwórz **Edit**, popraw dane oferty i kliknij **Save and send to InPost**. |

Automatyczna wysyłka nie obejmuje ofert oznaczonych jako **Draft**. Po włączeniu synchronizacji sprawdź też, czy **Submission of changed offers** ma zaznaczone **Enabled** w **InPost -> Settings -> Schedules**.


Automatyczne wykrywanie zmian produktu dotyczy ceny, stanu magazynowego, stawki podatku i zdjęć. Zmiana nazwy lub opisu produktu sama w sobie nie uruchamia automatycznej synchronizacji. Sprawdź te dane w formularzu oferty i zapisz albo wyślij ofertę, jeśli chcesz przekazać zmianę do InPost.

### Usunięcie lub wycofanie produktu

Gdy produkt albo wariant z ofertą InPost przestaje być dostępny w sklepie, wtyczka zamyka jego ofertę w InPost, żeby nie można jej było kupić. Dzieje się tak, gdy produkt lub wariant:

- przenosisz do kosza albo trwale usuwasz,
- zmieniasz z **Published** na **Draft**, **Pending Review** lub **Private**,
- w przypadku wariantu: wyłączasz go (odznaczasz **Enabled**).

Dla produktu zmiennego dotyczy to ofert wszystkich jego wariantów. Usunięcie jednego wariantu zamyka tylko jego ofertę.

| Stan oferty | Co robi wtyczka |
|---|---|
| Aktywna lub wyprzedana w InPost | Ustawia stan oferty na 0, anuluje zaplanowaną wysyłkę zmian i w ciągu kilku minut zamyka ofertę w InPost. Nieudane zamknięcie jest ponawiane trzy razy (po 1, 5 i 15 minutach), a potem zapisywane jako błąd API oferty. |
| W weryfikacji InPost albo w trakcie tworzenia | Ustawia stan na 0 i zamyka ofertę, gdy tylko InPost ją opublikuje. |
| Niewysłana do InPost | Oznacza ofertę jako **Draft**. |
| Zamknięta lub wygasła | Tylko oznacza ofertę. |

Takie oferty mają na liście **InPost -> Offers** znacznik **produkt usunięty**, a widok **Produkt usunięty** pokazuje je wszystkie. Oferty z tym znacznikiem nie są wysyłane do InPost, także ręcznie.

Gdy przywrócisz produkt z kosza i opublikujesz go ponownie, znacznik znika, a zaplanowane zamknięcie jest anulowane. Oferta zamknięta w międzyczasie nie jest wznawiana automatycznie: sprawdź dane produktu i kliknij **Reopen** na liście ofert.


## 8. Lista ofert

### Do czego służy ekran

Na ekranie **InPost -> Offers** sprawdzasz stan ofert połączonych z produktami sklepu. Możesz tu znaleźć ofertę, poprawić jej dane, wysłać ją do InPost, zamknąć, wznowić albo odświeżyć jej status.

![Lista ofert z filtrami, wyszukiwarką i kolumnami](../img/user-guide/08-01-lista-ofert.png)
*Rys. Lista ofert z filtrami, wyszukiwarką i bieżącym statusem.*

### Znajdź ofertę

1. W menu kliknij **InPost**, a następnie **Offers**.
2. Nad tabelą wybierz widok, na przykład **Draft**, **With validation errors**, **Processing**, **Not created** albo **To send**. Kliknij **All**, aby wrócić do pełnej listy.
3. Aby zawęzić listę według statusu, wybierz pozycję z listy **All statuses** i kliknij **Filter**.
4. Aby znaleźć konkretny produkt, wpisz nazwę produktu, SKU, EAN albo identyfikator oferty InPost w polu wyszukiwania i kliknij **Search offers**.
5. Kliknij nagłówek **Product**, pierwszą kolumnę **Status** albo **Sync**, aby posortować listę. Kliknij ponownie, aby zmienić kierunek sortowania. Bez wybranego sortowania najnowsze oferty są na górze.

Widok **With validation errors** pokazuje oferty, których dane blokują wysyłkę. **Processing** zawiera oferty, których wysłanie nadal jest przetwarzane. **Not created** pokazuje nieudane utworzenia. **To send** zawiera oferty oznaczone do ponownej synchronizacji.

### Czytaj kolumny

| Nagłówek na ekranie | Co zobaczysz |
| --- | --- |
| **Product** | Nazwę produktu i identyfikator oferty w InPost. Kliknij nazwę produktu, aby otworzyć formularz oferty. |
| **SKU / EAN** | SKU i EAN produktu. Brak EAN jest oznaczony na czerwono. |
| **Status** - pierwsza kolumna | Aktualny status oferty w InPost albo ostatni znany status lokalny. Wartości mogą być pokazane wielkimi literami. Przy statusach **Rejected**, **Validation error** i **Not created** pod statusem widać powód podany przez InPost. |
| **Validation** | Wynik sprawdzenia danych. Przy błędach zobaczysz pierwszy powód, który blokuje wysyłkę. |
| **Command** | Stan polecenia wysłania lub zmiany, na przykład oczekiwanie, powodzenie albo błąd. |
| **Sending** | Ostatni błąd wysyłki, jeśli wystąpił. |
| **Price** | Cena brutto i waluta przekazane dla oferty. |
| **Status** - druga kolumna | Liczba sztuk w magazynie. Etykieta tej kolumny powtarza nagłówek **Status**, chociaż pokazuje stan magazynowy. |
| **Sync** | Kiedy oferta była ostatnio synchronizowana. Etykieta **to send** oznacza, że zmiany czekają na wysłanie. |

### Rozpoznaj status oferty

Status opisuje ofertę, nie zamówienie. Jeśli wartość w tabeli jest pokazana wielkimi literami, porównaj ją z poniższym opisem.

| Status | Co oznacza | Co zrobić |
| --- | --- | --- |
| **Draft** (`DRAFT`) | Wersja robocza przechowywana w sklepie. Nie jest automatycznie wysyłana. | Sprawdź dane. Kliknij **Send**, gdy oferta jest gotowa, albo najpierw kliknij **Mark as ready**. |
| **Sent** (`SENT`) | Wysłano zgłoszenie do InPost, ale nie ma jeszcze końcowego potwierdzenia. | Poczekaj na wynik. Jeśli status długo się nie zmienia, kliknij **Refresh**. |
| **Processing** (`PENDING`) | InPost nadal przetwarza polecenie. | Poczekaj i sprawdź listę ponownie. Nie wysyłaj ponownie, gdy w kolumnie **Command** nadal trwa przetwarzanie. |
| **Created** (`CREATED`) | InPost utworzył ofertę, ale nie potwierdzono jeszcze, że jest aktywna w sprzedaży. | Poczekaj na kolejny status albo kliknij **Refresh**. |
| **Published** (`PUBLISHED`) | Oferta jest opublikowana i może być sprzedawana. | Nie musisz nic robić. Zmień ją lub zamknij, jeśli chcesz zakończyć sprzedaż. |
| **Active** (`ACTIVE`) | Oferta jest aktywna w sprzedaży. | Nie musisz nic robić, chyba że chcesz ją zmienić albo zamknąć. |
| **Updated** (`UPDATED`) | InPost potwierdził aktualizację aktywnej oferty. | Sprawdź cenę i dane produktu, jeśli właśnie je zmieniałeś. |
| **Reopened** (`REOPENED`) | Oferta została wznowiona i jest aktywna. | Nie musisz nic robić. |
| **Sold out** (`SOLDOUT`, na ekranie może być `SOLD OUT`) | InPost oznacza ofertę jako wyprzedaną, gdy sprzedaż wyczerpie jej stan w InPost. | Uzupełnij stan produktu w sklepie. Oferta produktu bez zarządzania stanem wraca do sprzedaży sama. Szczegóły znajdziesz poniżej, w części "Oferta wyprzedana". |
| **Closed** (`CLOSED`) | Oferta została zamknięta w InPost i nie jest sprzedawana. | Kliknij **Reopen**, jeśli chcesz wznowić sprzedaż. |
| **Expired** (`EXPIRED`) | Oferta wygasła i nie jest sprzedawana. | Sprawdź, czy nadal chcesz ją oferować. Kliknij **Reopen**, aby zgłosić wznowienie. |
| **Rejected** (`REJECTED`) | InPost odrzucił ofertę. | Odczytaj powód pod statusem w kolumnie **Status** lub w formularzu **Edit**, popraw dane i kliknij **Send**. |
| **Validation error** (`VALIDATION_FAILED`) | InPost zgłosił błąd walidacji oferty. | Odczytaj powód pod statusem albo otwórz **Edit**, popraw wskazane dane i ponownie kliknij **Send**. |
| **Not created** (`ERROR_NOT_CREATED`) | Nie udało się utworzyć oferty w InPost. | Sprawdź powód pod statusem, **Validation** i kolumnę **Sending**. Jeśli nie widzisz przyczyny, sprawdź logi WooCommerce lub skontaktuj się z opiekunem konta InPost. Popraw dane i kliknij **Send**. |

#### Oferta wyprzedana

InPost oznacza ofertę jako **Sold out**, gdy sprzedaż wyczerpie stan oferty w InPost. Oferta wraca do sprzedaży, gdy wtyczka wyśle do InPost nowy stan:

- Produkt z zarządzaniem stanem (śledzony stan magazynowy w **Product data -> Inventory**): zwiększ stan produktu w sklepie. Zmiana trafia do InPost w ramach **Submission of changed offers**.
- Produkt bez zarządzania stanem, ze statusem **In stock**: wtyczka sama wysyła ofertę ponownie po każdym wyprzedaniu. Oferta wraca do sprzedaży po najbliższych przebiegach **Event sync** i **Submission of changed offers**, domyślnie co 5 minut.

W obu przypadkach musi być włączone **Mark offers for submission after a product change** (**Automatic sync**) i zadanie **Submission of changed offers**. Oferty oznaczone jako **Draft** są pomijane.

Oferta wyprzedana jeszcze przed aktualizacją wtyczki nie wróci sama. Kliknij przy niej raz **Send**. Nie używaj **Reopen** do przywrócenia oferty wyprzedanej. Ta akcja służy do wznawiania ofert zamkniętych albo wygasłych.

### Używaj akcji przy ofercie

Najedź kursorem na nazwę produktu, aby wyświetlić akcje wiersza.

![Akcje dostępne po najechaniu na wiersz oferty](../img/user-guide/08-02-akcje-wiersza.png)
*Rys. Akcje pojedynczej oferty widoczne po najechaniu na jej wiersz.*

| Akcja | Co robi |
| --- | --- |
| **Edit** | Otwiera formularz oferty. |
| **Send** | Ponownie wysyła ofertę do InPost. Wysyłka zostanie zablokowana, jeśli dane mają błędy walidacji. |
| **Mark as ready** | Usuwa lokalne oznaczenie wersji roboczej. Nie wysyła oferty. |
| **Mark as draft** | Oznacza ofertę jako roboczą tylko w sklepie. Nie zamyka aktywnej oferty w InPost. |
| **Close** | Zamyka ofertę w InPost, więc nie jest dalej sprzedawana. Oferta nadal pozostaje na liście. |
| **Reopen** | Zgłasza wznowienie oferty zamkniętej albo wygasłej. |
| **Refresh** | Pobiera z InPost aktualny status oferty. |
| **Delete** | Usuwa lokalny rekord oferty po potwierdzeniu **Delete this offer locally?**. Nie usuwa oferty z InPost. |

Akcje **Close** i **Reopen** są dostępne tylko wtedy, gdy dany status pozwala na taką zmianę. Aktywnej oferty nie można usunąć lokalnie, dopóki jej nie zamkniesz.

#### Kiedy możesz użyć Reopen

Możesz wznowić ofertę tylko wtedy, gdy jej status to **Closed**, **Expired** albo **Sold out** i oferta ma identyfikator InPost. Zaznacz jedną ofertę i użyj **Reopen** w akcjach wiersza albo wybierz kilka ofert i użyj masowej akcji **Reopen**. W obu przypadkach obowiązują te same warunki. Wznowienie jest wysyłane do InPost, a wynik sprawdzisz po odświeżeniu statusu. Akcja jest widoczna także przy ofercie **Sold out**, ale taką ofertę przywraca uzupełnienie stanu (zobacz "Oferta wyprzedana").


> **Ważne:** **Delete** i **Delete locally** usuwają tylko zapis oferty z listy sklepu. InPost nie udostępnia trwałego usunięcia oferty. Aby zatrzymać sprzedaż, użyj **Close**, a nie usuwania lokalnego.

### Wykonaj akcję dla wielu ofert

1. Zaznacz pola wyboru przy ofertach, które chcesz zmienić.
2. Otwórz listę **Bulk actions** i wybierz jedną akcję.
3. Kliknij **Apply**.
4. Poczekaj, aż zadanie w tle się wykona. Wróć na listę lub ją odśwież, aby zobaczyć wynik. Jeśli operacja jest jeszcze w kolejce, ekran wyświetli informację o oczekujących zadaniach.

![Lista akcji masowych bez uruchamiania żadnej z nich](../img/user-guide/08-03-akcje-masowe.png)
*Rys. Dostępne akcje masowe. Nie wybieraj akcji ani nie klikaj Apply, jeśli nie chcesz ich uruchomić.*

| Akcja masowa | Co robi |
| --- | --- |
| **Send to InPost** | Wysyła zaznaczone oferty. Błędy walidacji zatrzymują wysyłkę danej oferty. |
| **Close** | Zamyka zaznaczone oferty w InPost. |
| **Reopen** | Zgłasza wznowienie zaznaczonych ofert, które można wznowić. |
| **Mark as ready** | Usuwa lokalne oznaczenie wersji roboczej. Nie wysyła ofert. |
| **Mark as draft** | Oznacza zaznaczone oferty jako robocze w sklepie. Nie zatrzymuje ich sprzedaży w InPost. |
| **Refresh from InPost** | Pobiera aktualne statusy zaznaczonych ofert z InPost. |
| **Delete locally** | Usuwa lokalne rekordy zaznaczonych ofert. Nie usuwa ofert z InPost. |
| **Edit attributes** | Otwiera edycję atrybutów InPost zaznaczonych ofert (do 200), opisaną w części [Edycja atrybutów wielu ofert](#edycja-atrybutów-wielu-ofert). |

Akcje wymagające połączenia z InPost są wykonywane w tle, w mniejszych partiach. Zmiana wersji roboczej jest lokalna i wykonuje się od razu. Jeśli oferta jest aktywna, najpierw użyj **Close**, a dopiero potem **Delete locally**.

### Edytuj atrybuty wielu ofert

Akcja masowa **Edit attributes** zmienia wartości atrybutów InPost w wielu ofertach naraz (do 200). Opis znajdziesz w części III: [Edycja atrybutów wielu ofert](#edycja-atrybutów-wielu-ofert).

### Status polecenia i automatyczne ponawianie

Kolumna **Command** pokazuje wynik asynchronicznego polecenia utworzenia oferty. To osobny status, niezależny od statusu oferty.

| **Command** | Co oznacza i co zrobić |
|---|---|
| **PENDING** | InPost jeszcze przetwarza polecenie. Poczekaj na kolejne sprawdzenie. |
| **SUCCESS** | InPost potwierdził wykonanie polecenia. Sprawdź status oferty, bo może być jeszcze **Created** zamiast **Published**. |
| **FAILURE** | Utworzenie oferty nie powiodło się. Przy niewykorzystanym limicie wtyczka automatycznie ponawia tworzenie do trzech razy po pierwszej próbie. Sprawdzenie statusu polecenia działa domyślnie co 3 minuty, a po wykryciu błędu ponowienie rozpoczyna się od razu. |

Po wykorzystaniu prób oferta otrzymuje status **Not created**. Sprawdź **Validation**, kolumnę **Sending** i logi. Jeśli nie widać konkretnej przyczyny, skontaktuj się z opiekunem konta InPost.

Po stanie **Not created** popraw dane i kliknij **Send**, aby ponowić utworzenie. Obserwuj **Command**. Jeśli ponownie widzisz **FAILURE**, sprawdź **Validation**, **Sending** i logi, a gdy nie ma konkretnej przyczyny, skontaktuj się z opiekunem konta InPost.


### Ponów wysyłkę po błędzie

1. Sprawdź kolumnę **Sending** oraz **Validation**. Otwórz ofertę przez **Edit**, aby zobaczyć jej dane i wskazany błąd.
2. Popraw dane, które blokują wysłanie, i zapisz ofertę.
3. Kliknij **Send** przy wierszu albo zaznacz ofertę i wybierz **Send to InPost**.
4. Jeśli **Command** nadal pokazuje przetwarzanie, poczekaj na wynik zamiast wysyłać drugi raz. Błędy tymczasowe mogą być ponawiane automatycznie. Po błędzie trwałym popraw przyczynę i wyślij ponownie.

### Synchronizuj zmiany z produktu

Jeśli oferta jest połączona z produktem, zmiany produktu mogą być wysyłane do InPost automatycznie. W **InPost -> Settings**, w sekcji **Offers**, pozostaw włączone **Automatic sync** i **Mark offers for submission after a product change**. Domyślnie ta opcja jest włączona. Zmienione oferty są wysyłane w tle; domyślny harmonogram **Submission of changed offers** działa co 5 minut. Dlatego zmiana może pojawić się w InPost dopiero po chwili.

Oferty oznaczone jako robocze nie są wysyłane automatycznie. Oznacz je jako gotowe i użyj **Send**, gdy chcesz je opublikować. Jeśli automatyczna synchronizacja nie działa, sprawdź w **InPost -> Settings**, w sekcji **Schedules**, czy **Submission of changed offers** jest włączone.


## 9. Zamówienia z InPost

### Jak zamówienia trafiają do sklepu

Wtyczka pobiera zamówienia z InPost automatycznie. Domyślnie synchronizacja okresowa odbywa się co 10 minut, a zmiany statusu są sprawdzane dodatkowo w ramach synchronizacji zdarzeń co 5 minut. Gdy zadania działają bez opóźnień, zamówienie zwykle pojawia się w ciągu kilku minut. Rzeczywisty czas zależy od działania zadań w tle i ustawionej częstotliwości.

Import nie wymaga żadnej akcji w panelu. Administrator z dostępem do serwera może uruchomić go od razu poleceniem WP-CLI opisanym w rozdziale 12.


Zamówienie ze statusem **Awaiting payment** (`CREATED`) nie jest jeszcze tworzone w WooCommerce. InPost sam akceptuje zamówienie po jego opłaceniu i zmienia status na **Accepted** (`ACCEPTED`); wtedy wtyczka tworzy zamówienie w sklepie. Nieopłacone zamówienie InPost po 12 godzinach anuluje (**Cancelled by InPost**, `REJECTED`). Wtyczka nie akceptuje ani nie odrzuca zamówień, tylko pokazuje status otrzymany z InPost. Imię, nazwisko i e-mail kupującego InPost przekazuje dopiero po opłaceniu i akceptacji zamówienia.

### Sprawdź listę zamówień

1. W panelu kliknij **InPost -> Orders**.
2. Nad tabelą sprawdź liczniki. Liczba **All** obejmuje pobrane zamówienia, **Pending** te, które nie mają jeszcze utworzonego zamówienia w WooCommerce, **Imported to WooCommerce** zamówienia już utworzone w sklepie, a **Import errors** nieudane próby importu.
3. Aby zawęzić wynik, wybierz status z listy **All statuses** i kliknij **Filter**. Lista obejmuje **Awaiting payment**, **Accepted**, **Refused by the seller**, **Cancelled by InPost** i **Cancelled by the buyer**.
4. Wpisz identyfikator InPost, imię i nazwisko kupującego albo jego e-mail w polu wyszukiwania i kliknij **Search orders**.
5. Odczytaj zamówienie w tabeli.

| Kolumna | Co pokazuje |
| --- | --- |
| **InPost ID** | Identyfikator zamówienia w InPost. |
| **Status** | Aktualny status zamówienia w InPost: nazwę statusu, a pod nią kod z API InPost, np. **Cancelled by InPost** i `REJECTED`. Przy statusach **Awaiting payment**, **Accepted** i **Cancelled by InPost** po najechaniu kursorem zobaczysz krótki opis. |
| **Buyer** | Imię i nazwisko kupującego. |
| **Email** | E-mail kupującego. |
| **Items** | Liczbę pozycji. |
| **Value** | Wartość zamówienia i walutę. |
| **Created** | Datę złożenia zamówienia w InPost. |

Gdy InPost nie przekazał danych kupującego, w miejscu kolumn **Buyer** i **Email** zobaczysz wyjaśnienie: przy zamówieniu oczekującym na płatność **Buyer details appear once the order is paid.**, a przy pozostałych **InPost provides buyer details only after the order is paid and accepted.** To nie jest błąd synchronizacji.

![Lista zamówień InPost](../img/user-guide/09-01-zamowienia-inpost.png)
*Rys. Lista zamówień z nazwą i kodem statusu. Dane kupujących na zrzucie są zamazane.*


### Rozpoznaj status zamówienia w InPost

| Status na liście (kod InPost) | Co oznacza | Co zobaczysz w WooCommerce |
| --- | --- | --- |
| **Awaiting payment** (`CREATED`) | Nowe zamówienie, kupujący jeszcze go nie opłacił. InPost zaakceptuje je automatycznie po opłaceniu, a nieopłacone po 12 godzinach anuluje. | Wtyczka jeszcze nie tworzy zamówienia w WooCommerce. Poczekaj na płatność i zmianę statusu w InPost. |
| **Accepted** (`ACCEPTED`) lub **Paid** (`PAID`) | Zamówienie zostało opłacone i zaakceptowane przez InPost. | Wtyczka importuje zamówienie jako opłacone. |
| **Sent** (`SENT`), **Delivered** (`DELIVERED`) lub **Completed** (`COMPLETED`) | InPost przekazuje dalszy status realizacji lub dostawy. | Jeśli zamówienie nie było jeszcze importowane, zostanie utworzone jako **Completed**. Jeśli już istnieje, wtyczka aktualizuje jego status zgodnie ze statusem InPost. |
| **Cancelled by InPost** (`REJECTED`) | Zamówienie nie zostało opłacone w ciągu 12 godzin albo InPost odrzucił je z przyczyn technicznych. | Nie powstaje nowe zamówienie WooCommerce. Jeśli zamówienie było wcześniej zaimportowane, jego status może zostać zmieniony na **Cancelled**. |
| **Cancelled by the buyer** (`CANCELED`, w starszych zapisach `CANCELLED`) | Kupujący anulował zamówienie. | Nie powstaje nowe zamówienie WooCommerce. Wcześniej zaimportowane zamówienie może otrzymać status **Cancelled**. |
| **Refused by the seller** (`REFUSED`) | Zamówienie zostało odrzucone przez sprzedawcę. Ten status może wystąpić w starszych zapisach. | Nie powstaje nowe zamówienie WooCommerce. Dla wcześniej zaimportowanego zamówienia status może zostać zmieniony na **Cancelled**. |
| **Refunded** (`REFUNDED`) | W InPost odnotowano zwrot płatności. | Status wcześniej zaimportowanego zamówienia zmienia się na **Refunded**. Sam ten status nie tworzy nowego zamówienia. |

### Znajdź zaimportowane zamówienie

1. W menu WordPressa kliknij **WooCommerce -> Orders**.
2. Otwórz zamówienie, które ma status zgodny z listą InPost. Zamówienie opłacone i zaakceptowane przez InPost zwykle ma status **Processing**.
3. W panelu **Order notes** odszukaj prywatną notatkę zaczynającą się od "Imported from InPost". Zawiera identyfikator i status zamówienia InPost oraz potwierdza płatność w marketplace.
4. Sprawdź pozycje. Nazwa produktu zawiera identyfikator oferty InPost w formacie "(InPost offer: ID)". W danych płatności zobaczysz metodę **InPost Von Halsky** i identyfikator transakcji.

![Pozycje i prywatne notatki zaimportowanego zamówienia](../img/user-guide/09-02-zamowienie-woo-pozycje-notatki.png)
*Rys. Pozycja z identyfikatorem oferty InPost i prywatne notatki w panelu zamówienia WooCommerce.*

Wtyczka zapisuje identyfikator i status InPost w danych zamówienia. Na ekranie najłatwiej rozpoznasz je po prywatnej notatce, danych płatności i nazwach pozycji. W polu **Order attribution** może pojawić się **Unknown**; nie używaj tego pola jako jedynego sposobu rozpoznania zamówienia z InPost.

Metoda **InPost Von Halsky** jest widoczna także w **WooCommerce -> Settings -> Payments**. To metoda techniczna, którą wtyczka oznacza zamówienia opłacone w InPost. Nigdy nie jest oferowana kupującym w kasie sklepu, dlatego nie musisz jej włączać ani konfigurować. Przy edycji danych płatności zaimportowanego zamówienia lista **Payment method** może pokazywać **Other**. Zapis zamówienia nie zmienia przy tym jego metody płatności.

Każda zmiana statusu WooCommerce spowodowana zdarzeniem InPost pojawia się także jako prywatna notatka statusu w zamówieniu. Pełną listę zdarzeń sprawdzisz w **InPost -> Events**, na karcie **Orders**. Możesz odfiltrować zdarzenia i otworzyć powiązane zamówienie. Wtyczka nie pokazuje pełnej historii zdarzeń w osobnej sekcji pojedynczego zamówienia WooCommerce.

### Sprawdź dane do faktury

Pod adresem rozliczeniowym zamówienia (**Billing**) wtyczka pokazuje wiersz **Invoice (InPost)**: **no**, gdy kupujący nie prosił o fakturę, **yes, company** dla faktury na firmę albo **yes, personal** dla faktury imiennej. Przy fakturze na firmę zobaczysz też **Tax ID** (NIP), a nazwę firmy w polu **Company** adresu rozliczeniowego. Dane kupującego są w adresie rozliczeniowym także wtedy, gdy nie prosił o fakturę.

### Sprawdź metodę dostawy i punkt odbioru

Otwórz zamówienie w **WooCommerce -> Orders** i sprawdź pozycję dostawy w sekcji pozycji zamówienia. Nazwa zależy od typu dostawy przekazanego przez InPost:

| Typ dostawy | Nazwa pozycji w WooCommerce |
|---|---|
| **APM** | **InPost Parcel Locker**. Jeśli InPost przekazał kod punktu, zobaczysz go w nawiasie przy nazwie. |
| **COURIER** | **InPost Kurier**. |
| Inny typ | **InPost — delivery**. |

Kwota dostawy jest zapisana jako pozycja wysyłki i w podsumowaniu zamówienia. Kod punktu odbioru przekazany przez InPost zostaje zapisany w zamówieniu.

Przy dostawie do paczkomatu (**APM**) sekcja **Shipping** zamówienia zawiera imię i nazwisko odbiorcy, jego telefon, jeśli InPost go przekazał, oraz wiersz adresu `Paczkomat InPost <kod>`, np. `Paczkomat InPost KRA010`. Ulicę, kod pocztowy i miasto paczkomatu zobaczysz tylko wtedy, gdy InPost przekaże adres paczkomatu. Adres domowy kupującego albo dane do faktury pozostają w sekcji **Billing**. Zamówienia zaimportowane przed aktualizacją wtyczki zachowują dotychczasowy adres wysyłki.

![Pozycja dostawy w zaimportowanym zamówieniu](../img/user-guide/09-03-zamowienie-metoda-dostawy.png)
*Rys. Pozycja dostawy InPost i jej kwota w zamówieniu WooCommerce.*

#### ShipX i zamówienia z marketplace

Wtyczka importuje zamówienia z marketplace razem z typem dostawy i kodem punktu odbioru. Przesyłkę dla takiego zamówienia przygotowujesz w swoim zwykłym procesie wysyłki, na przykład we wtyczce InPost ShipX, korzystając z kodu punktu widocznego przy pozycji dostawy i w adresie wysyłki.


### Status zamówienia w WooCommerce

| Status InPost | Status WooCommerce po imporcie lub aktualizacji |
| --- | --- |
| **Awaiting payment** (`CREATED`) | Nie powstaje zamówienie. |
| **Accepted** (`ACCEPTED`) lub **Paid** (`PAID`) | **Processing**. |
| **Sent**, **Delivered** lub **Completed** (`SENT`, `DELIVERED`, `COMPLETED`) | **Completed**. |
| **Cancelled by InPost**, **Cancelled by the buyer** lub **Refused by the seller** (`REJECTED`, `CANCELED`, `CANCELLED`, `REFUSED`) | **Cancelled** dla zamówienia, które zostało już zaimportowane. Anulowane lub odrzucone zamówienie nie jest importowane po raz pierwszy. |
| **Refunded** (`REFUNDED`) | **Refunded** dla wcześniej zaimportowanego zamówienia. |


### Co dzieje się ze stanem magazynowym

Domyślnie włączona opcja **Reduce stock on order import** zmniejsza stan magazynowy dopasowanych produktów o liczbę sztuk z zamówienia podczas importu. Znajdziesz ją w **InPost -> Settings**, w sekcji **Orders**, przy polu **Stock levels**.

Jeśli wyłączysz tę opcję, zamówienie zaimportowane z InPost w ogóle nie zmienia stanu magazynowego: ani przy imporcie, ani przy późniejszej zmianie statusu, edycji i zapisie zamówienia, anulowaniu czy zwrocie. Decyduje ustawienie z chwili importu, więc późniejsza zmiana opcji nie dotyczy zamówień już zaimportowanych.

Przy wyłączonej opcji stan w sklepie nie spada po sprzedaży w InPost. Jeśli InPost oznaczy ofertę produktu z zarządzaniem stanem jako **Sold out**, oferta wróci do sprzedaży dopiero po zmianie stanu produktu w sklepie.


Po imporcie sprawdź pozycje, notatki i status zamówienia, a następnie obsłuż wysyłkę w swoim zwykłym procesie WooCommerce i InPost. Wtyczka tworzy zamówienie i odzwierciedla status, który otrzyma z InPost.


## 10. E-maile WooCommerce przy zamówieniach InPost

Kupujący otrzymuje informacje o zakupie z InPost. Dzięki blokowaniu wiadomości możesz nie wysyłać mu drugiego, podobnego e-maila ze sklepu. Ustawienie dotyczy wyłącznie zamówień zaimportowanych z marketplace. Zwykłe zamówienia sklepu pozostają bez zmian i nadal podlegają standardowym ustawieniom WooCommerce.

### Ustaw blokowane wiadomości

1. Otwórz **InPost -> Settings** i przejdź do sekcji **Transactional emails**.
2. W **Email blocking** zostaw włączone pole **Block selected emails for InPost orders**.
3. W polu **Blocked emails** sprawdź listę wiadomości i wybierz, które mają nie być wysyłane dla zamówień marketplace.
4. W sekcji **Logging** pozostaw włączone **Log every blocked email**, jeśli chcesz zapisywać informację o zablokowanej wiadomości.
5. Kliknij **Save settings**.

Domyślnie blokowanie jest włączone, a wybrane są te wiadomości do kupującego:

| E-mail widoczny na ekranie | Co oznacza |
|---|---|
| **Order on-hold (customer_on_hold_order)** | Informacja o zamówieniu wstrzymanym. |
| **Processing order (customer_processing_order)** | Potwierdzenie przetwarzania zamówienia. |
| **Completed order (customer_completed_order)** | Informacja o zrealizowanym zamówieniu. |
| **Refunded order (customer_refunded_order)** | Informacja o zwrocie. |
| **Order details (customer_invoice)** | Wiadomość z danymi zamówienia. |
| **Customer note (customer_note)** | Wiadomość dołączana do notatki dla kupującego. |

Lista może zawierać też inne wiadomości WooCommerce lub zainstalowanych dodatków. Poza standardowymi wiadomościami dla kupującego możesz wybrać do zablokowania także e-maile administracyjne, na przykład **New order (new_order)**, **Cancelled order (cancelled_order)** i **Failed order (failed_order)**. Nie są one blokowane domyślnie, aby sklep nadal otrzymywał informację o sprzedaży.

Wiadomości związane z utworzeniem konta i resetowaniem hasła nie są dostępne do zablokowania. Dotyczą dostępu do konta, a nie potwierdzeń zamówienia.

![Ustawienia e-maili transakcyjnych](../img/user-guide/10-01-transactional-emails.png)
*Rys. Lista blokowanych wiadomości. Zaznaczenia na zrzucie pokazują bieżące ustawienia sklepu, a nie wartości domyślne.*

### Logi zablokowanych e-maili

Aby zobaczyć wpisy o zablokowanych wiadomościach:

1. W sekcji **Transactional emails** włącz **Log every blocked email**.
2. W sekcji **Diagnostics** włącz również **Extended logging**.
3. Kliknij **Save settings**.
4. Otwórz **WooCommerce -> Status -> Logs** i wybierz źródło **inpost-vonhalsky**.

Wpis pojawia się, gdy wiadomość z wybranej listy zostanie zablokowana dla zamówienia z InPost. Samo **Log every blocked email** nie wystarczy: przy wyłączonym **Extended logging** wpisy informacyjne nie są zapisywane. **Extended logging** dodaje również szczegóły komunikacji z InPost, dlatego po zakończeniu diagnozowania wyłącz je, jeśli nie potrzebujesz tych informacji.

### Co zobaczy kupujący i sklep

- Dla zamówienia z InPost kupujący otrzyma informację z marketplace. Sklep nie wyśle mu wybranych, zduplikowanych wiadomości WooCommerce.
- Każda wiadomość, której nie zaznaczysz w **Blocked emails**, zachowuje dotychczasowe działanie dla zamówień InPost.
- Powiadomienia administracyjne pozostają włączone domyślnie. Jeśli zaznaczysz je na liście, również zostaną zablokowane dla zamówień z InPost.
- Zamówienia składane zwyczajnie w sklepie nie są objęte tą blokadą.


## 11. Status integracji i diagnostyka

### Ekran InPost -> Status

Otwórz **InPost -> Status**, aby sprawdzić, czy integracja jest gotowa do pracy, które kontrole wymagają uwagi oraz czy synchronizacje i zadania w tle postępują.

![Ekran statusu integracji](../img/user-guide/11-01-status-integracji.png)
*Rys. Ekran Status z podsumowaniem, wynikami kontroli i historią synchronizacji.*

Na górze zobaczysz podsumowanie:

| Wynik | Co oznacza |
|---|---|
| **OK** | Kontrole nie wykryły błędu ani ostrzeżenia. |
| **WARNING** | Integracja działa, ale jedna lub więcej kontroli wymaga uwagi. |
| **ERROR** | Integracja nie jest gotowa. Najpierw usuń błędy wskazane w tabeli. |

Niżej znajduje się tabela kontroli. Każdy wiersz podaje nazwę sprawdzanego obszaru, stan oraz wynik lub wskazówkę. Niektóre wiersze pojawiają się tylko wtedy, gdy dotyczą sklepu, na przykład sprawdzenie łączności z API po użyciu przycisku **Check API connectivity**.

#### Kontrole środowiska i konfiguracji

| Kontrola | Stan i objaw | Co zrobić |
|---|---|---|
| **Plugin version** | **OK**. Wiersz pokazuje wersję i identyfikator wydania. | Jeśli wersja jest inna niż przekazana przez opiekuna sklepu, skontaktuj się z osobą, która dostarczyła wtyczkę. |
| **PHP version** | **ERROR**, gdy PHP jest starszy niż 8.1. | Poproś administratora hostingu o aktualizację PHP do wersji 8.1 lub nowszej. |
| **WooCommerce** | **ERROR**, gdy WooCommerce nie jest aktywne. | Aktywuj WooCommerce albo poproś administratora sklepu o sprawdzenie jego instalacji. |
| **Order storage (HPOS)** | **OK**. Wiersz informuje, czy sklep używa HPOS, czy obsługiwanych tabel postów. Oba wyniki są prawidłowe. | Nie musisz zmieniać sposobu przechowywania zamówień. |
| **InPost SDK** | **ERROR**, gdy instalacja wtyczki nie zawiera wymaganych składników. | Poproś dostawcę wtyczki o sprawdzenie paczki instalacyjnej lub jej ponowną instalację. |
| **Database tables** | **ERROR** oznacza brak wymaganych tabel. **WARNING** oznacza, że potrzebna jest migracja. | Zaktualizuj wtyczkę zgodnie z instrukcją instalacji. Jeśli komunikat zostaje, poproś administratora sklepu lub dostawcę wtyczki o naprawę instalacji. Nie zmieniaj bazy danych samodzielnie. |
| **Secret encryption** | **ERROR**, gdy zapisany sekret nie może zostać odczytany. | W **InPost -> Settings** wpisz ponownie **Client Secret**, zapisz ustawienia i połącz sklep ponownie. Jeśli niedawno zmieniano zabezpieczenia WordPressa, poproś administratora o sprawdzenie tej zmiany. |
| **Image URLs** | **WARNING**, gdy adresy sklepu nie używają HTTPS i nie ustawiono alternatywnego adresu zdjęć. | Włącz HTTPS w sklepie. Jeśli adresy zdjęć wymagają osobnej konfiguracji, uzupełnij **Alternative image base URL** w **InPost -> Settings**. |
| **API environment** | **WARNING** informuje, że sklep korzysta z testowego środowiska InPost. Oferty i zamówienia z tego środowiska nie trafiają na produkcję. | Jeśli sklep ma obsługiwać prawdziwe transakcje, sprawdź ustawienie **InPost sandbox** w **InPost -> Settings**. |
| **Credentials** | **ERROR**, gdy brakuje **Client ID** lub **Client Secret**. | Uzupełnij dane wygenerowane w Merchant Portalu w **InPost -> Settings**. Nie udostępniaj ich w zgłoszeniu ani zrzucie ekranu. |
| **OAuth2 authorization** | **ERROR**, gdy sklep nie ma aktywnego połączenia z InPost. | Otwórz **InPost -> Settings** i wybierz **Reconnect** albo **Connect to InPost**, zależnie od przycisku widocznego na ekranie. |
| **Organization** | **ERROR**, gdy nie wybrano organizacji. **WARNING** oznacza wyłączenie integracji albo brak dostępu konta do wybranej organizacji. | W sekcji **Connection** wybierz właściwą **Organization**. Jeśli konto utraciło dostęp, przywróć uprawnienia po stronie InPost, użyj **Refresh organization list** albo wybierz organizację, do której konto ma dostęp. |
| **API connectivity** | Ten wiersz pojawia się po użyciu **Check API connectivity**. **ERROR** oznacza brak odpowiedzi, **OK** oznacza, że API odpowiada. | Otwórz logi WooCommerce i sprawdź, czy połączenie z InPost oraz sieć sklepu działają prawidłowo. W razie powtarzającego się błędu poproś administratora sklepu o sprawdzenie połączenia. |
| **Test mode** | **WARNING** oznacza, że włączono testowy tryb komunikacji. | Przed obsługą prawdziwych zamówień wyłącz **Test mode** w **InPost -> Settings**, jeśli InPost nie zalecił inaczej. |

#### Kontrole katalogu i mapowań

| Kontrola | Stan i objaw | Co zrobić |
|---|---|---|
| **InPost categories** | **WARNING** **catalog not imported yet** oznacza, że nie pobrano jeszcze katalogu kategorii. | Kliknij **Sync categories**. Poczekaj, aż przebieg się zakończy, a następnie sprawdź wynik synchronizacji. |
| **Category tree consistency** | **WARNING** oznacza, że część kategorii nie ma jeszcze rozpoznanego rodzica. Zwykle znika po kolejnej synchronizacji. | Uruchom **Sync categories** ponownie. Jeśli ostrzeżenie pozostaje, sprawdź logi WooCommerce lub skontaktuj się z dostawcą wtyczki. |
| **InPost attributes** | **WARNING** **attributes not imported yet** oznacza, że atrybuty kategorii nie zostały jeszcze pobrane. | Kliknij **Sync attributes** i poczekaj na zakończenie przebiegu. |
| **Store category mapping** | **WARNING** **no mappings — offer publication will be blocked** oznacza, że żadna kategoria sklepu nie jest połączona z kategorią InPost. | Otwórz **InPost -> Category mapping** i połącz kategorie sklepu z odpowiednimi kategoriami końcowymi InPost. |

#### Kontrole zadań w tle

| Kontrola | Stan i objaw | Co zrobić |
|---|---|---|
| **Action Scheduler** | **ERROR** oznacza, że system zadań w tle jest niedostępny. Synchronizacje i automatyczne aktualizacje nie będą działać. | Poproś administratora sklepu o przywrócenie działania WooCommerce i zadań w tle. |
| **Job queue** | **WARNING** oznacza, że w kolejce są nieudane zadania. Wiersz pokazuje też liczbę oczekujących zadań. | Otwórz **WooCommerce -> Status -> Scheduled Actions**, wybierz **Failed** i sprawdź wpisy z grupy `inpost-vonhalsky`. Przyczyny szukaj również w logach WooCommerce. |
| **Cron** | Ten wiersz pojawia się, gdy zwykły WP-Cron jest wyłączony. **OK** oznacza, że systemowy cron uruchamia zadania. **WARNING** oznacza, że zadania czekają ponad 10 minut. | Poproś administratora hostingu o regularne uruchamianie zadań systemowych, najlepiej co minutę. Jeśli nie masz dostępu do serwera, przekaż administratorowi treść ostrzeżenia. |
| **Category sync** | **WARNING** **not run yet** oznacza, że nie ma jeszcze udanego przebiegu. **OK** oznacza, że synchronizacja trwa albo jest udany przebieg. | Jeśli synchronizacja nie była uruchamiana, kliknij **Sync categories**. Jeśli działa, poczekaj i sprawdź jej wynik w historii. |
| **Attribute sync** | **WARNING** **not run yet** oznacza, że nie ma jeszcze udanego przebiegu. **OK** oznacza, że synchronizacja trwa albo jest udany przebieg. | Jeśli synchronizacja nie była uruchamiana, kliknij **Sync attributes**. Jeśli działa, poczekaj i sprawdź jej wynik w historii. |

#### Przyciski i historia synchronizacji

Na ekranie Status możesz uruchomić synchronizację albo wykonać kontrolę łączności. Te przyciski nie zmieniają konfiguracji sklepu, ale synchronizacje pobierają dane z InPost i zapisują je w sklepie.

| Przycisk | Co robi i co zobaczysz |
|---|---|
| **Sync categories** | Rozpoczyna pobieranie kategorii InPost. Po uruchomieniu zobaczysz komunikat **Category sync started. Progress will appear below — the first import may take a few minutes.** Postęp i wynik pojawią się na ekranie Status. |
| **Cancel category sync** | Zatrzymuje kolejne partie kategorii. Bieżąca partia dokończy pracę. Przycisk jest widoczny, gdy synchronizacja już trwa. |
| **Sync attributes** | Rozpoczyna pobieranie atrybutów kategorii. Zobaczysz komunikat **Attribute sync started. This is the longest-running job — one request per leaf category.** |
| **Cancel attribute sync** | Zatrzymuje kolejne partie atrybutów po zakończeniu bieżącej partii. |
| **Check API connectivity** | Wykonuje dodatkowe zapytanie do API InPost. Wynik pojawi się w kontroli **API connectivity** jako **API is responding** albo **no response — check the WooCommerce logs**. |
| **Refresh without querying the API** | Odświeża ekran bez wykonywania zapytania do InPost. Ten przycisk pojawia się po użyciu kontroli łączności. |

Pod tabelą kontroli znajduje się sekcja **Recent syncs** z maksymalnie 12 ostatnimi przebiegami. Sprawdź kolumny:

| Kolumna | Co pokazuje |
|---|---|
| **Type** | Rodzaj synchronizacji, na przykład categories lub attributes. |
| **Status** | **RUNNING** oznacza trwający przebieg, **COMPLETED** zakończony, **FAILED** nieudany, a **CANCELLED** anulowany. |
| **Phase** | Aktualny etap przebiegu. |
| **Processed** | Liczbę przetworzonych pozycji. |
| **Errors** | Liczbę błędów zapisanych dla przebiegu. |
| **Start** i **Time** | Godzinę rozpoczęcia i czas trwania, jeśli przebieg się zakończył. |
| **Message** | Komunikat końcowy lub informacja o błędzie. |

Pod historią zobaczysz liczbę zadań oczekujących, trwających i nieudanych. Jeśli nie ma żadnej historii, ekran pokaże **No recorded runs.**

### Ekran InPost -> Events

Otwórz **InPost -> Events**, aby przejrzeć pobrane z InPost zdarzenia ofert i zamówień. Zdarzenia pokazują, jaki typ zmiany zarejestrowano i kiedy.

![Ekran zdarzeń ofert InPost](../img/user-guide/11-02-events-filters-and-table.png)
*Rys. Lista zdarzeń z filtrem typu, dat i odnośnikami do ofert.*

1. Wybierz kartę **Offers** albo **Orders**. Liczba obok karty oznacza liczbę zapisanych zdarzeń tego rodzaju.
2. W polu **All types** wybierz typ zdarzenia. Lista zawiera typy już zarejestrowane dla wybranej karty.
3. Opcjonalnie ustaw **From date** i **To date**, a następnie kliknij **Filter**.
4. Kliknij nagłówek **Occurred** albo **Recorded**, aby zmienić kolejność sortowania.
5. W wierszu zdarzenia sprawdź typ i odnośnik do powiązanej oferty albo zamówienia. Otwórz **View offer** lub numer zamówienia, aby przejść do lokalnego rekordu.

| Kolumna | Co pokazuje |
|---|---|
| **Event type** | Typ zdarzenia przekazany przez InPost, na przykład zmiana albo odrzucenie oferty. Lista typów zależy od zapisanych zdarzeń. |
| **Offer** lub **Order** | Powiązany rekord w sklepie. Jeśli zamówienie nie zostało zaimportowane, zobaczysz **not imported yet**. Jeśli lokalnej oferty nie ma, zobaczysz **no local offer**. |
| **Occurred** | Czas podany przez InPost. Jeśli go nie przekazano, zobaczysz **unknown**. |
| **Recorded** | Czas zapisania zdarzenia w sklepie. |

Aby sprawdzić zmianę oferty, wybierz **Offers**, odfiltruj typ zdarzenia, a następnie otwórz powiązaną ofertę. Przy typie **VALIDATION_FAILED** sprawdź komunikaty walidacji oferty. Dla zamówienia wybierz **Orders** i otwórz numer zamówienia, jeśli zostało już zaimportowane.

> **Uwaga:** Lista zdarzeń pokazuje typ, identyfikator i czas, ale nie pokazuje pełnych danych zdarzenia ani szczegółowego powodu odrzucenia. Jeśli sam typ nie wyjaśnia zmiany, sprawdź komunikaty na stronie oferty lub zamówienia oraz logi WooCommerce.

### Logi WooCommerce

Otwórz **WooCommerce -> Status -> Logs**. Logi wtyczki mają źródło `inpost-vonhalsky`.

![Logi WooCommerce dla integracji InPost](../img/user-guide/11-03-woocommerce-log-source.png)
*Rys. Lista logów z wybranym źródłem `inpost-vonhalsky`.*

![Otwarty plik logu z ukrytą treścią wpisów](../img/user-guide/11-05-log-viewer-redacted.png)
*Rys. Wpisy w otwartym pliku logu zamazano na zrzucie.*

1. W polu **Filter by log source** wybierz `inpost-vonhalsky`.
2. Kliknij **Filter**.
3. Kliknij nazwę źródła w wierszu, aby otworzyć plik logu. Kolejne pliki z tą nazwą mogą mieć dopisek z numerem części lub datą.
4. Sprawdź czas wpisu i jego poziom. Wpisy **warning** i **error** są zapisywane zawsze. Wpisy **info** i **debug** pojawiają się tylko po włączeniu rozszerzonego logowania.

W razie potrzeby otwórz **InPost -> Settings**, przejdź do sekcji **Diagnostics** i zaznacz **Log the content of API requests and responses** pod nagłówkiem **Extended logging**. To ustawienie dodaje szczegóły dotyczące komunikacji z InPost i zwiększa liczbę wpisów. Po zakończeniu diagnozowania wyłącz je, jeśli nie jest potrzebne.

Jeśli chcesz zapisywać informację o blokowaniu e-maili dla zamówień InPost, włącz również **Log every blocked email** w sekcji **Transactional emails**. Ten wpis pojawi się tylko wtedy, gdy włączone jest także **Log the content of API requests and responses** pod **Extended logging**.

### Narzędzie WordPress Site Health

Otwórz **Tools -> Site Health**. Testy InPost pojawiają się razem z pozostałymi testami witryny i pokazują te same kontrole co ekran Status. W Site Health nie jest wykonywane dodatkowe zapytanie do API InPost.

Jeśli test ma stan krytyczny lub zalecany, otwórz jego szczegóły. Odnośnik **Open the InPost integration status** prowadzi do **InPost -> Status**, gdzie możesz przeczytać pełną kontrolę i historię synchronizacji.

### Zadania działające w tle

Otwórz **WooCommerce -> Status -> Scheduled Actions**. Wtyczka zapisuje swoje zadania w grupie `inpost-vonhalsky`.

![Zadania oczekujące z widoczną grupą integracji](../img/user-guide/11-04-scheduled-actions-group-column.png)
*Rys. Lista zadań oczekujących. W kolumnie **Group** rozpoznasz zadania wtyczki.*

1. Wybierz kartę **Pending**, aby zobaczyć zadania oczekujące, albo **Failed**, aby przejrzeć nieudane.
2. Sprawdź kolumnę **Group**. Zadania wtyczki mają wartość `inpost-vonhalsky`. Kliknij nagłówek **Group**, aby posortować listę według grupy.
3. Porównaj **Status**, **Recurrence** i **Scheduled Date**. Wiele długo oczekujących albo nieudanych zadań może oznaczać problem z uruchamianiem kolejki.

W tym widoku nie ma osobnego filtra grupy. Użyj sortowania kolumny **Group**, aby łatwiej odszukać zadania wtyczki. Nie usuwaj ani nie uruchamiaj ręcznie zadań, jeśli nie wiesz, co robią.

WP-Cron lub skonfigurowany harmonogram systemowy musi regularnie uruchamiać kolejkę. Jeśli **InPost -> Status** pokazuje ostrzeżenie przy kontroli **Cron**, poproś administratora hostingu o uruchamianie zadań systemowych najlepiej co minutę. Opis komend administracyjnych znajdziesz w rozdziale 12.


## 12. Komendy WP-CLI

Ten rozdział jest przeznaczony dla administratora, który ma dostęp do serwera sklepu i korzysta z WP-CLI. Uruchamiaj komendy z konta serwera używanego do zarządzania właściwą instalacją WordPressa. Część operacji może długo pobierać dane i uruchamiać zadania w tle.

> **Ważne:** Przykłady z `--dry-run` nie wysyłają ofert ani nie importują zamówień. Komendy bez tego parametru mogą zmienić dane sklepu lub wysłać oferty do InPost. W szczególności nie uruchamiaj wysyłania ofert ani synchronizacji zamówień bez sprawdzenia poniższych opisów.

### `status`

Pokazuje kontrole integracji, ustawienia połączenia, katalogu i zadań. Bez dodatkowej opcji sprawdza zapisaną konfigurację. `--probe` wykonuje dodatkowe, rzeczywiste zapytanie do API InPost. `--verbose` dodaje szczegóły o kursorach zdarzeń, ostatnich synchronizacjach i kolejce zadań.

**Składnia i opcje:**

```text
wp inpost-vh status [--probe] [--verbose] [--format=<format>]
```

| Opcja | Działanie i wartości |
|---|---|
| `--probe` | Wykonuje dodatkowe zapytanie do API. |
| `--verbose` | Dodaje kursory zdarzeń, ostatnie przebiegi i liczbę zadań. |
| `--format=<format>` | Format wyników: `table`, `json`, `csv` albo `yaml`. Domyślnie `table`. |

Przykład:

```bash
wp inpost-vh status --verbose --format=json
```

### `sync-categories`

Pobiera drzewo kategorii InPost. Po zakończeniu śledzi automatycznie uruchomioną synchronizację atrybutów. Bez `--restart` kontynuuje istniejący przebieg.

**Składnia i opcje:**

```text
wp inpost-vh sync-categories [--restart] [--language=<language>]
```

| Opcja | Działanie i wartości |
|---|---|
| `--restart` | Anuluje bieżący przebieg kategorii i rozpoczyna nowy. |
| `--language=<language>` | Ustawia język nowego przebiegu. Bez tej opcji używany jest język API zapisany w ustawieniach. |

Przykład:

```bash
wp inpost-vh sync-categories --restart
```

### `sync-attributes`

Pobiera atrybuty i słowniki InPost. Bez `--restart` kontynuuje istniejący przebieg. Jeśli przez 20 kolejnych iteracji nie ma postępu, komenda kończy się błędem zamiast działać bez końca.

**Składnia i opcje:**

```text
wp inpost-vh sync-attributes [--restart] [--language=<language>]
```

| Opcja | Działanie i wartości |
|---|---|
| `--restart` | Anuluje bieżący przebieg atrybutów i rozpoczyna nowy. |
| `--language=<language>` | Ustawia język nowego przebiegu. Bez tej opcji używany jest język API zapisany w ustawieniach. |

Przykład:

```bash
wp inpost-vh sync-attributes --language=pl
```

### `sync-events`

Pobiera zdarzenia ofert lub zamówień, aby uzupełnić lokalną listę zdarzeń. Domyślnie przetwarza oba strumienie.

**Składnia i opcje:**

```text
wp inpost-vh sync-events [--stream=<stream>]
```

| Opcja | Działanie i wartości |
|---|---|
| `--stream=<stream>` | Wymagana wartość to dokładnie `offer`, `order` albo `both`. Domyślnie `both`. Inna wartość kończy się błędem. |

Przykład:

```bash
wp inpost-vh sync-events --stream=order
```

### `sync-orders`

Pobiera i importuje zamówienia marketplace. Jedyną opcją jest `--dry-run`; nie wolno podawać innych opcji ani argumentów.

**Składnia i opcja:**

```text
wp inpost-vh sync-orders [--dry-run]
```

| Opcja | Działanie |
|---|---|
| `--dry-run` | Pobiera dane do podglądu, ale nie zapisuje i nie importuje zamówień. |

Przykład bez zmian w sklepie:

```bash
wp inpost-vh sync-orders --dry-run
```

### `sync-organizations`

Odświeża listę organizacji dostępnych dla połączenia z InPost i podaje liczbę znalezionych organizacji. Nie przyjmuje opcji ani argumentów.

**Składnia:**

```text
wp inpost-vh sync-organizations
```

Przykład:

```bash
wp inpost-vh sync-organizations
```

### `send-offer`

Wysyła jedną ofertę. Wybierz lokalny identyfikator oferty albo identyfikator produktu WooCommerce. `--product` wybiera najnowszą ofertę tego produktu. `--dry-run` sprawdza walidację i pokazuje problemy, ale niczego nie wysyła. Podaj dokładnie jeden selektor.

**Składnia i opcje:**

```text
wp inpost-vh send-offer <offer_id> [--dry-run]
wp inpost-vh send-offer --product=<product_id> [--dry-run]
```

| Argument lub opcja | Działanie |
|---|---|
| `<offer_id>` | Lokalny identyfikator jednej oferty; nie łącz go z `--product`. |
| `--product=<product_id>` | Wybiera najnowszą ofertę produktu WooCommerce; nie łącz z `<offer_id>`. |
| `--dry-run` | Waliduje ofertę bez wysyłania. |

Przykład bez wysyłania:

```bash
wp inpost-vh send-offer 123 --dry-run
```

### `send-offers`

Wysyła wiele ofert albo wykonuje tylko podgląd walidacji. Musisz podać przynajmniej jeden selektor. `--dry-run` nie wysyła ofert. Rzeczywiste wysłanie wymaga potwierdzenia; `--yes` pomija pytanie o potwierdzenie.

**Składnia i opcje:**

```text
wp inpost-vh send-offers (--ids=<ids>|--category=<inpost_category_id>|--status=<status>|--all) [--dry-run] [--yes]
```

| Opcja | Działanie i wartości |
|---|---|
| `--ids=<ids>` | Rozdzielana przecinkami lista lokalnych identyfikatorów ofert, na przykład `12,13,14`. |
| `--category=<inpost_category_id>` | Ogranicza wybór do ofert przypisanych do kategorii InPost o podanym identyfikatorze. |
| `--status=<status>` | Filtruje po statusie oferty, na przykład `DRAFT`, `SENT` lub `CLOSED`. Status `DRAFT` oznacza ofertę gotową, ale jeszcze niewysłaną. |
| `--all` | Wybiera wszystkie oferty niebędące lokalnymi wersjami roboczymi. Możesz dodatkowo zawęzić wybór innym filtrem. |
| `--dry-run` | Sprawdza dopasowane oferty i pokazuje problemy walidacji, ale niczego nie wysyła. |
| `--yes` | Pomija potwierdzenie rzeczywistego wysyłania. Nie łącz z `--dry-run`, jeśli chcesz wysłać oferty. |

Jeśli choć jedna oferta nie zostanie wysłana, komenda kończy się kodem niezerowym. Przykład bez wysyłania:

```bash
wp inpost-vh send-offers --status=DRAFT --dry-run
```

### `refresh-offer`

Pobiera aktualny stan jednej oferty z InPost i aktualizuje lokalny stan w sklepie. Nie ma opcji `--dry-run`.

**Składnia:**

```text
wp inpost-vh refresh-offer <offer_id>
```

Przykład:

```bash
wp inpost-vh refresh-offer 123
```

### `refresh-offers`

Pobiera aktualny stan wielu ofert. Musisz podać co najmniej jeden selektor. Nie ma opcji `--dry-run`; odświeżenia, które się nie powiodą, powodują niezerowy kod zakończenia.

**Składnia i opcje:**

```text
wp inpost-vh refresh-offers (--ids=<ids>|--category=<inpost_category_id>|--status=<status>|--all)
```

| Opcja | Działanie i wartości |
|---|---|
| `--ids=<ids>` | Rozdzielana przecinkami lista lokalnych identyfikatorów ofert. |
| `--category=<inpost_category_id>` | Ogranicza wybór do ofert przypisanych do kategorii InPost o podanym identyfikatorze. |
| `--status=<status>` | Filtruje po statusie oferty, na przykład `SENT` albo `CLOSED`. `DRAFT` może wskazać gotowe, jeszcze niewysłane oferty. |
| `--all` | Wybiera wszystkie oferty niebędące lokalnymi wersjami roboczymi. |

Przykład:

```bash
wp inpost-vh refresh-offers --status=SENT
```

### Kody zakończenia

| Kod | Znaczenie |
|---|---|
| `0` | Komenda zakończyła się pomyślnie. Samo ostrzeżenie w wyniku nie zawsze oznacza błąd. |
| Niezerowy | Komenda wykryła błąd, na przykład nieprawidłową opcję, brak wymaganej konfiguracji, błąd walidacji, nieudaną synchronizację albo problem z API. |

Dla `status` wynik **WARNING** sam w sobie nie powoduje niezerowego kodu. Wynik **ERROR** powoduje niezerowy kod. `send-offers` zwraca kod niezerowy, jeśli nie uda się wysłać co najmniej jednej wybranej oferty.


## 13. Najczęstsze problemy

Każdy opis zawiera objaw, możliwą przyczynę i kolejny krok. W komunikatach po angielsku pozostawiono dokładne brzmienie z panelu.

### Połączenie i logowanie do InPost

| Problem | Rozwiązanie |
|---|---|
| Logowanie do InPost kończy się błędem przekierowania (np. *redirect_uri mismatch*, *invalid redirect*) | Redirect URI w aplikacji w Merchant Portalu różni się od adresu pokazanego we wtyczce — [Pułapki Redirect URI](#pułapki-redirect-uri). |
| InPost odrzuca poprawne Client ID / Client Secret | Sprawdź, czy **InPost sandbox** jest wyłączone. Dane z Merchant Portalu działają tylko w środowisku produkcyjnym. Zapisz ustawienia i kliknij **Reconnect**. |
| Połączenie się udaje, ale część operacji kończy się błędem uprawnień (np. brak kategorii, błąd wysyłki oferty) | Aplikacja w portalu nie ma wszystkich [scope'ów](#utwórz-aplikację-w-merchant-portalu). Zaznacz brakujące, kliknij **Zapisz zmiany** w portalu, a we wtyczce **Reconnect**. |
| Po ponownym wygenerowaniu Client Secret w portalu wtyczka traci połączenie | Poprzedni sekret przestał działać. Wpisz nowy w **InPost -> Settings**, zapisz ustawienia i kliknij **Reconnect**. |
| Lista **Organization** jest pusta | Kliknij **Refresh organization list**. Jeśli nadal jest pusta, konto Merchant Portalu nie ma dostępu do organizacji — skontaktuj się z opiekunem w InPost. |
| Oferty nie zmieniają statusu, zamówienia nie przychodzą | Zadania w tle nie są uruchamiane — [Zadania w tle (cron)](#zadania-w-tle-cron). |

### Oferty

#### 1. Oferta nie przechodzi walidacji z powodu kategorii

**Objaw:** Przy ofercie widzisz `No mapped InPost category.` albo ofertę zablokowaną z powodu kategorii.

**Przyczyna:** Kategoria sklepu przypisana do produktu nie jest połączona z kategorią InPost albo oferta nie ma przypisanej kategorii InPost.

**Co zrobić:** Otwórz **InPost -> Category mapping** i połącz kategorię sklepu z właściwą kategorią końcową InPost. Sprawdź, czy produkt należy do tej kategorii sklepu. Wróć do oferty i ponownie sprawdź walidację.

#### 2. Oferta blokuje brak wymaganego atrybutu

**Objaw:** Widzisz komunikat o braku mapowania, na przykład `Required attribute "Kolor" is not mapped to any product field.` albo `Required attribute "Kolor" is mapped to "Color", but the product has no value there.` Na liście produktów może pojawić się `2 required category attributes are not mapped.`

**Przyczyna:** Wymagany atrybut kategorii InPost nie jest połączony z polem produktu albo połączone pole nie ma wartości. W gotowym komunikacie nazwa atrybutu lub pola oraz liczba braków są wstawiane automatycznie.

**Co zrobić:** Otwórz **InPost -> Attribute mapping**, wybierz kategorię i połącz każdy wymagany atrybut z właściwym polem produktu. Uzupełnij brakującą wartość produktu, a potem ponownie sprawdź ofertę.

#### 3. EAN jest pusty lub nie przechodzi kontroli

**Objaw:** Widzisz `Publishing without an EAN is not possible.` albo `The EAN has an invalid check digit — check for a typo.`

**Przyczyna:** Produkt nie ma EAN albo wpisany kod ma nieprawidłową cyfrę kontrolną.

**Co zrobić:** Sprawdź wartość w polu **EAN** produktu lub oferty i wpisz prawidłowy kod producenta. Nie twórz własnego numeru. Jeśli produkt nie ma EAN, ustawienie **Allow an offer without an EAN** może potraktować jego brak jako ostrzeżenie, gdy produkt ma markę i numer producenta. Sprawdź z InPost, czy możesz go użyć; InPost nadal może odrzucić ofertę.

#### 4. InPost odrzuca adres zdjęcia

**Objaw:** Widzisz `The image URL doesn't use HTTPS — InPost will reject the offer. Enable HTTPS on your store or set an alternative image base URL in settings.` albo `The image URL points to a host unreachable from the internet (localhost, .local, .test, or a private address). InPost must be able to download the file.`

**Przyczyna:** Adres zdjęcia nie używa HTTPS albo prowadzi do miejsca, do którego InPost nie może dotrzeć z internetu.

**Co zrobić:** Włącz HTTPS w sklepie i sprawdź, czy zdjęcie można otworzyć z publicznego internetu. Jeśli sklep tworzy adresy zdjęć bez HTTPS, uzupełnij **Alternative image base URL** w **InPost -> Settings**. Nie używaj adresu lokalnego ani prywatnego.

#### 5. Opis jest za krótki

**Objaw:** Widzisz `The description is shorter than the 100 characters InPost requires — the offer will not be published until you lengthen it.`

**Przyczyna:** Opis oferty ma mniej niż 100 znaków.

**Co zrobić:** Otwórz ofertę, uzupełnij pole **Description** do wymaganej długości i sprawdź, czy opis zawiera informacje o tym produkcie. Kliknij **Save and send to InPost**, gdy walidacja nie pokazuje już błędu.

#### 6. Oferta pozostaje w stanie przetwarzania

**Objaw:** Oferta długo ma stan **Processing** albo pojawiają się komunikaty `The previous submission of this offer is still being processed by InPost.`, `InPost is still processing the submission.` lub `InPost hasn't reported the command status yet — waiting.`

**Przyczyna:** InPost przyjął zgłoszenie, ale nie zwrócił jeszcze końcowego statusu. Kolejna próba wysłania tej samej oferty może zostać wstrzymana do czasu zakończenia poprzedniej.

**Co zrobić:** Nie wysyłaj ponownie tej samej oferty, dopóki poprzednie zgłoszenie jest przetwarzane. Sprawdź ofertę w **InPost -> Offers**, historię w **InPost -> Events** i kolejkę na ekranie Status. W **InPost -> Settings -> Schedules** sprawdź, czy **Command status checks** ma włączone **Enabled**. Jeśli zadania czekają, poproś administratora hostingu o sprawdzenie WP-Cron.

#### 7. InPost odrzuca dane oferty albo wymaga ręcznej weryfikacji

**Objaw:** Widzisz `InPost rejected the data — check the list of validation errors.`, `InPost rejected the request as invalid. Check the offer data.` albo komunikat `Offer creation failed N times — the offer requires manual review.`, gdzie N to liczba nieudanych prób.

**Przyczyna:** Dane oferty nie spełniają wymagań InPost albo kolejne próby utworzenia oferty nie powiodły się.

**Co zrobić:** Otwórz ofertę i przeczytaj pełną listę błędów walidacji. Popraw wskazane pola, sprawdź też kategorię, wymagane atrybuty, EAN i zdjęcia. Jeśli pojawiła się informacja o ręcznej weryfikacji, sprawdź logi WooCommerce przed ponownym wysłaniem. Gdy dane są poprawne, użyj **Save and send to InPost**.

#### 8. Połączenie z InPost wygasło

**Objaw:** Widzisz `InPost authorization has expired or was revoked. Reconnect in the plugin settings.` albo `Not authorized with InPost. Reconnect in settings.`

**Przyczyna:** InPost wygasił lub unieważnił zgodę sklepu.

**Co zrobić:** Otwórz **InPost -> Settings** i kliknij **Reconnect**. Zaloguj się do InPost, zatwierdź połączenie i wróć do ustawień. Sprawdź, czy wybrana **Organization** nadal jest dostępna, a następnie sprawdź **InPost -> Status**.

#### 9. Operacja czeka na ponowienie po błędzie połączenia

**Objaw:** W logu lub przy ofercie widzisz `Could not connect to InPost. The operation will be retried.` albo `The InPost request rate limit was exceeded. The operation will be retried automatically.`

**Przyczyna:** Połączenie z InPost jest chwilowo niedostępne albo InPost ogranicza liczbę zapytań.

**Co zrobić:** Poczekaj na automatyczną ponowną próbę i nie uruchamiaj od razu tej samej operacji ponownie. Sprawdź **InPost -> Status** oraz logi w **WooCommerce -> Status -> Logs**. Jeśli komunikat wraca, poproś administratora sklepu o sprawdzenie połączenia sieciowego.

### Zamówienia, e-maile i zadania

#### 10. Zamówienie z InPost nie pojawia się w WooCommerce

**Objaw:** Zamówienie jest widoczne w InPost, ale nie ma go na liście zamówień WooCommerce.

**Przyczyna:** Zamówienie ma w InPost status **Awaiting payment** (`CREATED`), czyli kupujący jeszcze go nie opłacił. Wtyczka tworzy zamówienie w WooCommerce dopiero wtedy, gdy InPost zaakceptuje opłacone zamówienie (**Accepted**, `ACCEPTED`, albo **Paid**, `PAID`). Nieopłacone zamówienie InPost po 12 godzinach anuluje (**Cancelled by InPost**, `REJECTED`) i nie trafia ono do sklepu. Przyczyną może też być wyłączona synchronizacja zamówień albo zatrzymana kolejka zadań.

**Co zrobić:** Otwórz **InPost -> Orders** i odszukaj zamówienie po identyfikatorze InPost. Jeśli ma status **Awaiting payment**, poczekaj na płatność; zamówienie pojawi się w WooCommerce po kolejnej synchronizacji. Jeśli ma status **Cancelled by InPost** albo **Cancelled by the buyer**, nie zostanie zaimportowane. Jeśli zamówienia nie ma na liście, w **InPost -> Settings -> Schedules** sprawdź, czy **Order sync** ma włączone **Enabled**, a na ekranie **InPost -> Status** sprawdź kolejkę zadań i kontrolę **Cron**.

#### 11. Zmiana produktu nie aktualizuje oferty

**Objaw:** Zmieniono produkt w WooCommerce, ale oferta InPost nie odzwierciedla zmiany.

**Przyczyna:** W **Automatic sync** musi być włączone **Mark offers for submission after a product change**. Automatyczne oznaczenie do wysłania uruchamiają zmiany ceny, stanu magazynowego, stawki podatku i listy zdjęć. Zmiana samej nazwy, opisu lub atrybutu nie uruchamia tej automatycznej wysyłki.

**Co zrobić:** Otwórz **InPost -> Settings -> Offers** i sprawdź, czy pod nagłówkiem **Automatic sync** zaznaczono **Mark offers for submission after a product change**. Dla zmiany, która nie uruchamia automatycznej wysyłki, otwórz ofertę, zaktualizuj jej dane i użyj **Save and send to InPost**. Sprawdź wynik w **InPost -> Events**.

#### 12. Kupujący nie otrzymał e-maila ze sklepu

**Objaw:** Kupujący z zamówienia InPost nie dostał wybranej wiadomości WooCommerce.

**Przyczyna:** Włączono **Block selected emails for InPost orders**, a wybrana wiadomość znajduje się na liście **Blocked emails**. To ustawienie dotyczy zamówień zaimportowanych z InPost; zwykłe zamówienia sklepu nie są nim objęte.

**Co zrobić:** Otwórz **InPost -> Settings -> Transactional emails**. Sprawdź **Block selected emails for InPost orders** i listę **Blocked emails**. Usuń zaznaczenie przy wiadomości, którą sklep ma wysyłać. Aby zapisać informację o zablokowanej wiadomości w logu, włącz **Log every blocked email** oraz zaznacz **Log the content of API requests and responses** pod **Extended logging** w sekcji **Diagnostics**.

#### 13. Akcja zbiorcza nie daje natychmiastowego wyniku

**Objaw:** Po użyciu akcji zbiorczej nie widzisz od razu zmian albo pojawia się komunikat w rodzaju `Queued the "Close" operation for 12 offers. You'll see progress by refreshing this list.` Przy tworzeniu ofert możesz zobaczyć `Queued offer creation for 5 products. They will appear in the offers list shortly.` Nazwa operacji i liczby zależą od tego, co zaznaczyłeś.

**Przyczyna:** Akcja została umieszczona w kolejce i wykonuje się w tle.

**Co zrobić:** Nie uruchamiaj tej samej akcji ponownie od razu. Otwórz **InPost -> Offers**, odśwież listę i kliknij **View queue status**. Jeśli kolejka stoi, sprawdź **InPost -> Status** oraz **WooCommerce -> Status -> Scheduled Actions**. Poproś administratora hostingu o sprawdzenie harmonogramu zadań.

#### 14. Nie można usunąć aktywnej oferty

**Objaw:** Przy próbie usunięcia widzisz `The offer is active on InPost. Close it first — deleting it only locally would leave it on sale unsupervised.`

**Przyczyna:** Oferta jest nadal aktywna na marketplace. Usunięcie we wtyczce dotyczy tylko rekordu w sklepie, więc aktywna oferta zostałaby w sprzedaży bez nadzoru.

**Co zrobić:** Najpierw zamknij ofertę w InPost i zaczekaj na potwierdzenie zmiany statusu. Dopiero wtedy usuń jej lokalny rekord, jeśli nie jest już potrzebny.

#### 15. Lista kategorii lub atrybutów jest pusta

**Objaw:** Nie możesz wybrać kategorii InPost albo lista atrybutów jest pusta. Na ekranie Status widzisz **catalog not imported yet** lub **attributes not imported yet**.

**Przyczyna:** Katalog kategorii albo atrybutów nie został jeszcze pobrany lub zadanie synchronizacji nie zakończyło się.

**Co zrobić:** Otwórz **InPost -> Status**. Kliknij **Sync categories**, poczekaj na zakończenie i sprawdź wynik w **Recent syncs**. Następnie kliknij **Sync attributes**. Jeśli zadanie pozostaje w kolejce albo ma status nieudany, sprawdź **Scheduled Actions**, logi WooCommerce i kontrolę **Cron**.

### Dostęp do menu InPost

#### Nie widzisz menu InPost albo otrzymujesz odmowę dostępu

**Objaw:** Menu **InPost** nie pojawia się w panelu WordPress albo ekran wtyczki informuje, że nie masz uprawnień.

**Przyczyna:** Twoja rola nie ma uprawnienia `manage_inpost_vonhalsky`, którego wtyczka wymaga do wyświetlenia menu i otwarcia ekranów.

**Co zrobić:** Poproś administratora WordPressa o przyznanie roli uprawnienia `manage_inpost_vonhalsky`. Jeśli używasz własnej roli, samo prawo do zarządzania zamówieniami WooCommerce może nie wystarczyć. Po zmianie roli wyloguj się i zaloguj ponownie.

### Pułapki Redirect URI

Logowanie do InPost kończy się błędem, gdy Redirect URI w aplikacji w Merchant Portalu **choć trochę** różni się od adresu, który pokazuje wtyczka w **InPost -> Settings**, w panelu **Connection status**, w wierszu **Redirect URL to register with InPost**. Najczęstsze różnice:

| Pułapka | Przykład błędu | Jak powinno być |
|---|---|---|
| `http` zamiast `https` | `http://sklep.pl/wp-json/inpost-vonhalsky/v1/oauth/callback` | `https://sklep.pl/wp-json/inpost-vonhalsky/v1/oauth/callback` |
| `www` vs bez `www` | `https://www.sklep.pl/...` przy sklepie działającym na `https://sklep.pl` | Domena dokładnie taka jak w adresie sklepu |
| Ukośnik na końcu | `.../oauth/callback/` | `.../oauth/callback` |
| Zmiana bezpośrednich odnośników | Adres z `/wp-json/...` zapisany w portalu, a sklep ma w **Settings -> Permalinks** ustawienie **Plain** (wtedy adres ma postać `https://sklep.pl/?rest_route=/inpost-vonhalsky/v1/oauth/callback`) | Po każdej zmianie ustawień bezpośrednich odnośników skopiuj adres z wtyczki ponownie i zaktualizuj go w portalu |
| Prefiks językowy (WPML, Polylang) | `https://sklep.pl/en/wp-json/...` | Dokładnie adres pokazany przez wtyczkę |
| Literówka lub spacja przy wklejaniu | ` https://sklep.pl/...` | Skopiuj adres z wtyczki i wklej bez zmian |

> Najpewniej: **zawsze kopiuj adres z panelu Connection status**, nie wpisuj go ręcznie. Po zmianie Redirect URI w portalu kliknij **Zapisz zmiany**, a we wtyczce **Reconnect**.

### Kontakt ze wsparciem

Jeśli problem nie ustępuje:

1. Otwórz **InPost -> Status** i zrób zrzut ekranu tabeli kontroli oraz sekcji **Recent syncs**.
2. Zapisz dokładną treść komunikatu błędu (z ekranu wtyczki albo z **WooCommerce -> Status -> Logs**, źródło `inpost-vonhalsky`).
3. Skontaktuj się ze swoim opiekunem w InPost; pytania o API i Merchant Portal kieruj na [apiportal@inpost.pl](mailto:apiportal@inpost.pl). Dołącz opis problemu, zrzuty ekranu i komunikat błędu.

> **Nie wysyłaj** Client Secret ani tokenów. Przed wysłaniem zrzutu ekranu zamaż Client ID i dane kupujących.

---

## Funkcje zaawansowane

Funkcje poniżej nie są potrzebne do wystawienia pierwszej oferty. Sięgnij po nie, gdy podstawowa integracja działa.

### Uzupełnianie ofert z katalogu InPost

**Kto:** Ty. Funkcja jest domyślnie włączona; nie musisz jej konfigurować, żeby wystawić pierwszą ofertę.

Gdy w **InPost -> Settings -> Offers** zaznaczono **InPost catalogue hints**, przy tworzeniu ofert roboczych z listy produktów wtyczka pyta katalog InPost o każdy produkt (po EAN, a bez EAN po nazwie):

- produkt bez zmapowanej kategorii, ale z EAN, nie jest blokowany na ekranie wystawiania. Jeśli katalog zna produkt i jego kategoria jest zsynchronizowana, najbardziej szczegółowa kategoria sklepu produktu zostaje powiązana z tą kategorią InPost (pozostałe produkty tej kategorii też z tego skorzystają). Jeśli katalog go nie zna, produkt jest pomijany;
- puste pola nowej oferty (marka, model, super model, numer producenta, wymiary) i atrybuty bez wartości są uzupełniane z katalogu.

**Atrybuty z katalogu** są dopasowywane najpierw po identyfikatorze, a potem po nazwie. Katalog InPost często zwraca ten sam atrybut (np. „Kolor”) pod identyfikatorem z innej kategorii, więc dopasowanie po nazwie (**Hint attributes by name**, domyślnie włączone) jest zwykle tym, co pozwala skopiować wartości. Wartości słownikowe są dopasowywane do słownika kategorii tak jak w mapowaniu wartości; wartość bez odpowiednika i wartość nieliczbowa dla atrybutu liczbowego są pomijane.

W formularzu oferty, w wierszu **InPost catalogue**, przycisk **Fill from the InPost catalogue** działa niezależnie od ustawienia:

1. Wyszukaj po EAN albo po nazwie (pole jest wypełnione EAN-em oferty) i wybierz produkt z listy.
2. Bez **Overwrite existing values** uzupełniane są tylko puste pola i atrybuty, których oferta nie wysyła. Z zaznaczoną opcją nadpisywane są także wartości ustawione ręcznie, a oferta przechodzi do kategorii z katalogu (jak przy **Change category…**).
3. Kliknij **Fill in the offer**. Strona się przeładuje z podsumowaniem: ile atrybutów uzupełniono, ile dopasowano po nazwie i ile pominięto. Zapisz wcześniej zmiany w formularzu.

Odpowiedzi katalogu są pamiętane przez **Hint cache lifetime** (domyślnie 24 h), więc ponowne zapytanie o ten sam EAN nie trafia do API. Wartości z katalogu są zapisywane jako osobne źródło: zmiany produktu ich nie nadpisują.

![Ekran wystawiania: produkty bez zmapowanej kategorii z ostrzeżeniem o kategorii z katalogu](../img/user-guide/06-06-wystawianie-z-katalogu.png)

![Panel Fill from the InPost catalogue w formularzu oferty](../img/user-guide/07-05-uzupelnij-z-katalogu.png)

Przykład wystawienia z katalogu:

1. W **Products** zaznacz produkty z kategorii sklepu, która nie ma jeszcze mapowania (np. „Kawa”), wybierz **List on InPost** i kliknij **Apply**.
2. Na ekranie wystawiania produkty z EAN mają status **WARNINGS** z uwagą, że kategoria zostanie pobrana z katalogu InPost. Kliknij **Create draft offers**.
3. Wtyczka pyta katalog o pierwszy produkt, mapuje kategorię „Kawa” na kategorię z katalogu (np. **Supermarket › Produkty spożywcze › Kawy › Kawa mielona**) i uzupełnia markę, model i atrybuty oferty.
4. Kolejne produkty z „Kawy” korzystają już z tego mapowania; ich puste pola i atrybuty pasujące do tej kategorii też są uzupełniane z katalogu.
5. Sprawdź utworzone szkice w **InPost -> Offers**. Produkty, których katalog nie zna, zostają pominięte z komunikatem – zmapuj ich kategorię ręcznie.

Ponieważ mapowanie dotyczy całej kategorii sklepu, sprawdzaj kategorię pierwszej oferty z danej kategorii sklepu. Jeśli w jednej kategorii sklepu są różne rodzaje produktów, zmień kategorię oferty przez **Change category…** albo zmapuj kategorie sklepu ręcznie przed wystawieniem.

### Edycja atrybutów wielu ofert

**Kto:** Ty. Otwierasz ją z listy **InPost -> Offers**.

Zaznacz oferty (do 200, także z różnych kategorii InPost), wybierz akcję masową **Edit attributes** i kliknij **Apply**. Na ekranie edycji:

- lista zawiera atrybuty kategorii zaznaczonych ofert; atrybut o tej samej nazwie i typie w kilku kategoriach (np. „Kolor”) jest jedną pozycją, edytowaną we wszystkich; przy atrybucie widać typ, liczbę kategorii i ofert oraz zmapowane pole WooCommerce,
- zaznacz do 20 atrybutów i dla każdego wybierz operację:
  - **Set value** – wartość wpisana albo wybrana ze słownika; zapisana na stałe, synchronizacja produktu jej nie nadpisze; wartość słownikowa jest dopasowywana po nazwie w słowniku każdej kategorii,
  - **Clear** – czyści wartość; wartość z produktu jej nie uzupełni,
  - **Restore from product** – usuwa wartość ustawioną w ofercie; atrybut znów pochodzi z mapowania produktu,
  - **Map to a WooCommerce field** – zapisuje wybrane pole w mapowaniu atrybutu we wszystkich kategoriach zaznaczonych ofert (dotyczy też innych i przyszłych ofert tych kategorii) i pobiera wartości z produktów,
- kliknij **Preview changes**: tabela pokazuje dla każdej oferty i atrybutu wartość obecną i nową oraz wynik **change**, **no change** albo **skipped** z powodem, a nad nią zmiany mapowania kategorii,
- **Apply** jest aktywne tylko wtedy, gdy podgląd zawiera zmianę, i wymaga potwierdzenia.

Pomijane są oferty w trakcie weryfikacji InPost, oferty usuniętych produktów, oferty, których kategoria nie ma danego atrybutu, oraz wartości spoza słownika danej kategorii. Zmienione oferty już wystawione w InPost wysyła zadanie **Submission of changed offers**; szkice zmieniają się tylko w sklepie. Każda zmiana jest zapisywana w logu wtyczki.

![Ekran edycji atrybutów wielu ofert](../img/user-guide/08-04-edycja-atrybutow.png)

![Podgląd zmian przed zastosowaniem](../img/user-guide/08-05-podglad-zmian-atrybutow.png)

#### Przykłady

**Ta sama wartość w wielu ofertach.** Wszystkie kubki z kolekcji są produkowane w Polsce. Zaznacz ich oferty, wybierz **Edit attributes**, przy **Kraj pochodzenia** zaznacz pole wyboru, zostaw **Set value** i wpisz `Polska`. Kliknij **Preview changes**: przy każdej ofercie zobaczysz **—** → **Polska** i wynik **change**. Kliknij **Apply (N changes)** i potwierdź.

**Pobieranie wartości z pola produktu.** Kod producenta jest w sklepie zapisany w SKU. Przy **Kod producenta** wybierz **Map to a WooCommerce field** i w drugiej liście **SKU**. Podgląd pokaże nad tabelą zmianę mapowania kategorii (np. **Kawa mielona · Kod producenta: — not mapped — → SKU**), a w tabeli SKU każdego produktu jako nową wartość. Po **Apply** także przyszłe oferty z tej kategorii będą pobierać kod producenta z SKU.

**Usunięcie błędnej wartości.** Atrybut **Certyfikat** został wypełniony omyłkowo. Wybierz **Clear** – oferta przestanie go wysyłać, a zmiany produktu go nie uzupełnią. Jeśli wartość ma znów pochodzić z produktu, wybierz **Restore from product**.

**Oferty z różnych kategorii.** Gdy zaznaczysz kawę i herbatę, atrybut **Kraj pochodzenia** występujący tylko w kategorii kawy zostanie zmieniony w ofertach kawy, a przy ofertach herbaty podgląd pokaże **skipped** z powodem „Kategoria oferty nie ma tego atrybutu”. To nie jest błąd – te oferty po prostu zostaną bez zmian.

### Inne funkcje opisane w części II

| Funkcja | Gdzie |
|---|---|
| Ceny InPost: zmiana procentowa i zaokrąglenie dla wszystkich ofert | [3. Ustawienia → InPost prices](#inpost-prices) |
| Cena ręczna pojedynczej oferty | [7. Edycja oferty → Sekcje formularza](#sekcje-formularza) |
| Zmiana kategorii InPost istniejącej oferty | [Zmiana kategorii InPost](#zmiana-kategorii-inpost) |
| Ręczne dopasowanie wartości sklepu do słownika InPost | [Mapowanie wartości na słownik](#mapowanie-wartości-na-słownik) |
| Kopiowanie mapowania atrybutów z innej kategorii | [Kopiowanie mapowania z innej kategorii](#kopiowanie-mapowania-z-innej-kategorii) |
| Komendy serwera (dla IT) | [12. Komendy WP-CLI](#12-komendy-wp-cli) |

---

## Słowniczek

| Pojęcie | Znaczenie |
|---|---|
| **Merchant Portal** | Panel InPost dla sprzedawców; tworzysz w nim aplikację i dane dostępowe dla wtyczki. |
| **Aplikacja (API)** | Wpis w Merchant Portalu, przez który wtyczka łączy się z InPost; ma Client ID, Client Secret, Redirect URI i scope'y. |
| **Client ID / Client Secret** | Login i hasło aplikacji do API InPost. Secret jest poufny jak hasło. |
| **OAuth2** | Standard bezpiecznego logowania: wtyczka przekierowuje do InPost, logujesz się tam i zatwierdzasz dostęp, a wtyczka dostaje token (bez poznawania Twojego hasła). |
| **Token** | Przepustka do API wydana po połączeniu; wtyczka odnawia ją automatycznie. |
| **Redirect URI** | Adres w Twoim sklepie, na który InPost wraca po zalogowaniu; musi być identyczny we wtyczce i w portalu. |
| **Scope** | Zakres uprawnień aplikacji, np. `api:offers:write` = prawo do tworzenia i zmiany ofert. |
| **Sandbox / produkcja** | Środowisko testowe InPost / środowisko prawdziwej sprzedaży. Dane z Merchant Portalu są produkcyjne. |
| **Organizacja** | Konto sprzedawcy w InPost, w ramach którego wystawiasz oferty. |
| **Cron / WP-Cron** | Harmonogram zadań. WP-Cron to wbudowany harmonogram WordPressa, uruchamiany przy odwiedzinach strony; systemowy cron uruchamia go niezależnie od ruchu. |
| **Scheduled Actions (Action Scheduler)** | Kolejka zadań WooCommerce, w której wtyczka zapisuje swoje zadania w tle (**WooCommerce -> Status -> Scheduled Actions**). |
| **WP-CLI / komenda** | Polecenie wpisywane na serwerze (np. `wp inpost-vh status`) — robi to IT. |
| **HPOS** | Nowy sposób przechowywania zamówień w WooCommerce; wtyczka obsługuje go i klasyczny sposób. |
| **SKU** | Twój wewnętrzny kod produktu. |
| **EAN / GTIN** | Kod kreskowy produktu (8, 12, 13 lub 14 cyfr). |
| **MPN (numer producenta)** | Numer katalogowy nadany przez producenta. |
| **GPSR** | Unijne rozporządzenie o ogólnym bezpieczeństwie produktów — wymaga m.in. danych producenta i informacji o bezpieczeństwie. |
| **Kategoria końcowa (liść)** | Najniższy poziom drzewa kategorii InPost; tylko do niej można przypisać ofertę. |
| **Atrybut WooCommerce** | Cecha produktu w sklepie, np. kolor albo rozmiar (**Products -> Attributes**). |
| **Wariant** | Wersja produktu zmiennego, np. rozmiar M; każdy wariant to osobna oferta InPost. |
| **Atrybut InPost** | Parametr wymagany lub opcjonalny w kategorii InPost (np. „Kolor”); jego wartość wtyczka bierze z atrybutu, pola produktu albo stałej wartości. |
| **Słownik** | Zamknięta lista dopuszczalnych wartości atrybutu InPost. |
| **Oferta robocza (Draft)** | Oferta zapisana tylko w sklepie, jeszcze niewysłana do InPost. |
| **Weryfikacja** | Sprawdzenie oferty przez InPost po wysłaniu (statusy **Sent** / **Processing**) przed publikacją. |
| **Katalog InPost** | Baza produktów InPost, z której wtyczka może uzupełniać dane ofert po EAN albo nazwie. |
| **ShipX** | Wtyczka InPost do tworzenia przesyłek i etykiet. |
