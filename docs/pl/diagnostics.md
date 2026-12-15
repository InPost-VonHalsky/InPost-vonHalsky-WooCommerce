# Diagnostyka

## Ekran Status

**WP Admin → InPost → Status** (`admin.php?page=inpost-vh-status`, `src/Admin/Screen/StatusScreen.php`). To jedno miejsce, od którego powinno zaczynać się każde zgłoszenie wsparcia: każda kontrola wykonywana przez `Support\Health`, ostatnie historie synchronizacji, głębokość kolejki oraz ręczne wyzwalacze — wszystko bez dostępu do powłoki serwera.

> [ZRZUT EKRANU 1] Ekran Status — cały widok: podsumowanie, przyciski akcji, tabela kontroli, historia synchronizacji.

### Podsumowanie ogólne

Nad tabelą kontroli wyświetlany jest jeden komunikat zbiorczy, wyliczony jako najgorsza z napotkanych severity (`Health::worst()`):

| Severity | Znaczenie |
|---|---|
| `error` | Integracja **nie jest gotowa** — poniżej znajdują się błędy do usunięcia. Co najmniej jedna kontrola zwróciła `error`. |
| `warning` | Integracja działa, ale są rzeczy warte uwagi. |
| `ok` | Integracja jest gotowa do pracy — żadna kontrola nie zwróciła `error` ani `warning`. |

`Health::is_ready()` zwraca `true` dokładnie wtedy, gdy najgorsza severity to nie `error` (tzn. `ok` lub `warning` obie liczą się jako „gotowa”).

### Ręczne akcje (przyciski)

- **Synchronizuj kategorie** / **Anuluj synchronizację kategorii** — w zależności od tego, czy przebieg już trwa (`admin-post.php?action=inpost_vh_sync_categories_now` / `...=inpost_vh_cancel_run&run=<id>`, oba chronione nonce'em).
- **Synchronizuj atrybuty** / **Anuluj synchronizację atrybutów** — analogicznie.
- **Sprawdź łączność z API** / **Odśwież bez odpytywania API** — przełącznik parametru `?probe=1` w URL ekranu. Bez tego parametru kontrola `Łączność z API` nie jest wykonywana wcale (unika niepotrzebnego wywołania sieciowego przy każdym wejściu na ekran); z `probe=1` wykonywane jest jedno prawdziwe zapytanie do API.
- Anulowanie działa na granicy partii — bieżąca partia dokończy pracę, kolejna nie wystartuje (komunikat wyświetlany pod przyciskami, gdy trwa przebieg).

### Pełna lista kontroli `Health::checks()`

Kontrole są pogrupowane w cztery kategorie i wyliczane w tej kolejności.

#### Środowisko (`environment_checks`)

| Kontrola (`id`) | Etykieta | Kiedy `error` | Kiedy `warning` |
|---|---|---|---|
| `php` | Wersja PHP | PHP < 8.1 | — |
| `woocommerce` | WooCommerce | `WC_VERSION` niezdefiniowane (WooCommerce nieaktywne) | — |
| `hpos` | Magazyn zamówień (HPOS) | nigdy | nigdy — zawsze `ok`, komunikat informuje, czy HPOS jest włączony czy używane są tabele postów (oba obsługiwane) |
| `sdk` | SDK InPost | SDK całkowicie brakuje (`composer install` i `composer build` nie zostały uruchomione) | nigdy — wariant nieprefiksowany („plain”) to nadal `ok`, ale z komunikatem ostrzegającym o możliwej kolizji Guzzle z inną wtyczką |
| `tables` | Tabele bazy danych | brakuje którejkolwiek z 21 tabel wtyczki | wymagana migracja schematu (`dbDelta` wykryłby zmiany) |
| `encryption` | Szyfrowanie sekretu | zapisany Client Secret istnieje, ale nie da się go odszyfrować bieżącym kluczem (zwykle: zmieniły się sole WordPressa w `wp-config.php`) | nigdy |
| `https` | Adresy zdjęć | nigdy | sklep działa na HTTP i nie ustawiono alternatywnego adresu bazowego zdjęć — InPost odrzuca oferty ze zdjęciami linkowanymi bez HTTPS; to najczęstsza przyczyna nieudanych publikacji |

#### Konfiguracja (`configuration_checks`)

| Kontrola (`id`) | Etykieta | Kiedy `error` | Kiedy `warning` |
|---|---|---|---|
| `credentials` | Dane dostępowe | brak Client ID lub Client Secret | — |
| `connection` | Autoryzacja OAuth2 | brak działającego połączenia (`ConnectionManager::status()['connected']` fałsz) | — |
| `organization` | Organizacja | integracja skonfigurowana, ale nie wybrano organizacji | integracja świadomie wyłączona w ustawieniach (`ORGANIZATION_ID = disabled`) |
| `api` | Łączność z API | wykonywana **tylko** z `?probe=1`; `error` gdy próba wywołania API nie odpowiada | — |
| `test_mode` | Tryb testowy | nigdy | tryb testowy włączony (wysyłany nagłówek `X-Mock-Bypass`) — ostrzeżenie, by wyłączyć przed pracą na prawdziwych danych |

#### Katalog (`catalogue_checks`)

Pomijane w całości, jeśli którakolwiek z 21 tabel jeszcze nie istnieje.

| Kontrola (`id`) | Etykieta | Kiedy `warning` |
|---|---|---|
| `categories` | Kategorie InPost | katalog kategorii jeszcze nie zaimportowany (0 aktywnych liści) |
| `category_parents` | Spójność drzewa kategorii | są kategorie, których rodzic nie został jeszcze rozwiązany (API opisało kategorię, którego rodzica nie zwróciło — zwykle mija po kolejnej synchronizacji); kontrola pojawia się tylko, gdy taki przypadek istnieje |
| `attributes` | Atrybuty InPost | atrybuty jeszcze nie zaimportowane (0 powiązań) |
| `mapping` | Mapowanie kategorii sklepu | brak żadnego mapowania kategorii sklepu na kategorie InPost — publikacja ofert będzie blokowana |

#### Przetwarzanie w tle (`scheduling_checks`)

| Kontrola (`id`) | Etykieta | Kiedy `error` | Kiedy `warning` |
|---|---|---|---|
| `action_scheduler` | Action Scheduler / Kolejka zadań | Action Scheduler całkowicie niedostępny (brak funkcji `as_schedule_recurring_action` itp. — zadania w tle nie będą działać); jeśli niedostępny, pozostałe kontrole tej grupy są pomijane | są nieudane akcje w kolejce z grupy `inpost-vonhalsky` |
| `cron` | Cron | nigdy | stała `DISABLE_WP_CRON` jest ustawiona na prawdę — trzeba zapewnić, że systemowy cron uruchamia `wp action-scheduler run` |
| `run_sync_categories` | Synchronizacja kategorii | nigdy | brak jeszcze żadnego zakończonego przebiegu (`ok`, gdy ostatni przebieg zakończył się sukcesem, z czasem od zakończenia) |
| `run_sync_attributes` | Synchronizacja atrybutów | nigdy | jw. dla atrybutów |

## Gdzie szukać logów

Logger wtyczki (`src/Log/Logger.php`) publikuje przez `wc_get_logger()` WooCommerce, ze źródłem (`source`) `inpost-vonhalsky`. Logi są więc widoczne standardowo pod:

**WooCommerce → Status → Logi**, wybierz plik zaczynający się od `inpost-vonhalsky-`.

> [ZRZUT EKRANU 2] WooCommerce → Status → Logi z wpisami źródła `inpost-vonhalsky`.

Ostrzeżenia i błędy są logowane zawsze, niezależnie od ustawień. Włączenie **Rozszerzone logowanie** (`Settings::EXTENDED_LOGS`, ekran Ustawienia → sekcja Diagnostyka) dodatkowo zapisuje treść zapytań i odpowiedzi API — przydatne przy diagnozowaniu odrzuceń ofert, ale generuje znacznie więcej wpisów; nie zostawiać włączonego trwale na produkcji bez potrzeby.

## Jak sprawdzić kolejkę Action Schedulera

Wszystkie zadania wtyczki (cykliczne i jednorazowe) są w grupie Action Schedulera `inpost-vonhalsky` (`Scheduler::GROUP`).

1. **Z panelu administracyjnego:** WooCommerce → Status → Zaplanowane akcje (Scheduled Actions), przefiltruj po grupie `inpost-vonhalsky`. Tam widać zarówno zadania oczekujące (`pending`), w trakcie (`in-progress`), ukończone (`complete`), nieudane (`failed`), jak i anulowane (`canceled`) — dokładnie te same statusy, które agreguje `Scheduler::counts()` i pokazuje kontrola `action_scheduler` na ekranie Status.
2. **Z ekranu Status wtyczki:** kontrola „Kolejka zadań” pokazuje liczbę oczekujących i nieudanych akcji bez konieczności przechodzenia do ekranu WooCommerce.
3. **Z WP-CLI (komenda WooCommerce, nie tej wtyczki):** `wp action-scheduler list --group=inpost-vonhalsky` / `wp action-scheduler run --group=inpost-vonhalsky` — pakiet `wp-cli/action-scheduler-command` dostarczany przez WooCommerce, dostępny niezależnie od stanu rejestracji własnych komend tej wtyczki (patrz [wp-cli.md](wp-cli.md)).

> [ZRZUT EKRANU 3] WooCommerce → Status → Zaplanowane akcje, przefiltrowane grupą `inpost-vonhalsky`.

Gdy `DISABLE_WP_CRON` jest ustawione (typowe na hostingach z zewnętrznym crontabem), zadania **oczekujące** pozostaną w kolejce, dopóki coś nie wywoła `wp action-scheduler run` (lub odpowiednika) — stąd ostrzeżenie `cron` na ekranie Status i w ustawieniach.

## Mapowanie sekcja → źródło

| Sekcja | Plik źródłowy |
|---|---|
| Ekran Status, podsumowanie, akcje | `src/Admin/Screen/StatusScreen.php` |
| Wszystkie kontrole `Health` | `src/Support/Health.php` |
| Logi | `src/Log/Logger.php` |
| Kolejka Action Schedulera | `src/Scheduler/Scheduler.php` (`counts()`, `GROUP`) |
| Historia przebiegów synchronizacji | `src/Sync/SyncRunRepository.php`, tabela `sync_run` (`src/Db/Schema.php`) |
