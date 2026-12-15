# Konfiguracja

Wszystkie ustawienia mają jedną prawdę: klasę `src/Config/Settings.php`. Każdy klucz istnieje jako stała klasy, wartości domyślne i granice (`bounds()`) są zdefiniowane w jednym miejscu, a ekran ustawień (`src/Admin/Screen/SettingsScreen.php`) renderuje pola generycznie z tej samej listy co sanitizer (`src/Config/SettingsSanitizer.php`). Ustawienia trafiają do jednej opcji WordPressa `inpost_vh_settings` (autoloaded).

Ekran: **WP Admin → InPost → Ustawienia** (`admin.php?page=inpost-vh-settings`).

## Panel stanu połączenia

Nad formularzem ustawień renderowany jest panel „Stan połączenia” (`SettingsScreen::render_connection_panel()`) pokazujący:

- pigułkę stanu: „Połączono” / „Brak połączenia”,
- czas do wygaśnięcia tokenu dostępu (odświeżany automatycznie),
- przyciski **Połącz z InPost** / **Połącz ponownie** / **Rozłącz**,
- przyciski **Testuj połączenie** i **Testuj API** (AJAX, `src/Admin/Ajax/ConnectionAjax.php`) — to dwa oddzielne testy, bo sam udany refresh tokenu nie gwarantuje, że konto ma właściwy scope lub organizację; „Testuj API” wykonuje najtańsze uwierzytelnione zapytanie do API,
- literalny adres przekierowania OAuth2 do zgłoszenia w InPost: `rest_url('inpost-vonhalsky/v1/oauth/callback')`.

## Przepływ OAuth 2.0 / PKCE

Zaimplementowany w `src/Auth/OAuth2Service.php`, `src/Auth/Rest/CallbackController.php`, `src/Auth/ConnectionManager.php` i `src/Admin/Post/AuthActions.php`.

1. Kliknięcie **Połącz z InPost** prowadzi na `admin-post.php?action=inpost_vh_connect` (chronione nonce'em), obsługiwane przez `AuthActions::connect()`. Dzięki temu `client_id` i wartość `state` nigdy nie trafiają do HTML strony ustawień — istnieją wyłącznie w nagłówku `Location`.
2. `OAuth2Service::begin_authorization()` generuje:
   - `code_verifier` (32 losowe bajty, base64url, RFC 7636),
   - `code_challenge` = SHA-256(verifier), metoda `S256`,
   - `state` (24 losowe bajty, base64url),
   i zapisuje je w tabeli `wp_inpost_oauth_state` (TTL 600 s, pojedyncze użycie) — nie w transient/sesji, ponieważ callback jest niezalogowanym endpointem REST, a transient może zostać wyparty przez cache obiektowy pod presją pamięci.
3. Przeglądarka trafia na skonfigurowany `authorization_service_url` z parametrami `response_type=code`, `client_id`, `redirect_uri`, `scope`, `state`, `code_challenge`, `code_challenge_method=S256`. Żądany zakres (`OAuth2Service::SCOPES`): `api:categories:read api:offers:read api:offers:write api:orders:read api:orders:write`.
4. Po zalogowaniu InPost przekierowuje na `GET /wp-json/inpost-vonhalsky/v1/oauth/callback` (trasa bez wymogu uwierzytelnienia — ochronę przed CSRF zapewnia jednorazowy wiersz `state`, nie nonce). `CallbackController::handle()` wywołuje `OAuth2Service::exchange_code()`.
5. Po pomyślnej wymianie kodu tokeny (access, refresh, TTL, scope) są zapisywane zaszyfrowane przez `TokenStore`. Strona wynikowa wysyła `postMessage` do **dokładnego** origin okna, które otworzyło popup (nigdy `'*'`), i zamyka się; gdy okna otwierającego brak (zablokowany popup, Safari ITP, ręcznie wklejony URL), następuje przekierowanie z powrotem do ustawień z flagą wyniku (`inpost_vh_oauth=success|error` i `inpost_vh_reason`) — nigdy z kodem, stanem ani tokenem w URL.
6. `ConnectionManager::access_token()` jest jedynym miejscem, z którego pobiera się token dostępu do wywołań API. Odświeżanie tokenu jest serializowane blokadą (`Support\Lock`, atomowy INSERT do `wp_options`, TTL 60 s) — InPost rotuje refresh tokeny (użycie unieważnia poprzedni), więc dwa równoległe odświeżenia (Action Scheduler + admin-ajax + WP-CLI mogą działać jednocześnie) muszą być zsynchronizowane, inaczej przegrany proces dostaje `invalid_grant` i może niepotrzebnie wymusić ponowne połączenie sklepu.
7. Odrzucenie `invalid_grant` lub HTTP 401 przez endpoint tokenu jest traktowane jako trwałe — tokeny są od razu czyszczone i odpalany jest hook `inpost_vh_reauth_required`, po którym trzeba połączyć się ponownie ręcznie. Inne błędy są traktowane jako przejściowe (ponawiane automatycznie przy kolejnym wywołaniu).
8. **Rozłączenie** (`AuthActions::disconnect()`) tylko czyści tokeny lokalnie — InPost nie udostępnia endpointu unieważniania autoryzacji, co ekran ustawień komunikuje wprost.

### Szyfrowanie sekretów

`src/Config/Secrets.php` szyfruje Client Secret oraz zapisane tokeny metodą AEAD: XChaCha20-Poly1305 przez `libsodium`, gdy dostępny, w przeciwnym razie AES-256-GCM przez OpenSSL. Klucz jest domyślnie wyprowadzany z sol (salts) WordPressa; można go zastąpić stałą `INPOST_VH_ENCRYPTION_KEY` zdefiniowaną np. w `wp-config.php`. Każdy szyfrogram niesie odcisk palca klucza, więc po rotacji sol wtyczka rozpoznaje „zaszyfrowano innym kluczem” i prosi o ponowne wpisanie sekretu, zamiast fałszywie zgłaszać błąd uwierzytelnienia.

## Sekcje ustawień

### Połączenie

| Pole | Klucz `Settings::` | Typ | Domyślnie |
|---|---|---|---|
| Client ID | `CLIENT_ID` | tekst | `''` |
| Client Secret | `CLIENT_SECRET` | hasło (szyfrowane) | `''` |
| Adres API | `API_URL` | URL | `https://stage-api.inpost-group.com/inpsa` |
| Adres usługi autoryzacji | `AUTH_URL` | URL | `https://stage-account.inpost-group.com/oauth2/authorize` |
| Endpoint organizacji (opcjonalnie) | `ORGS_ENDPOINT` | URL | `''` (wyprowadzany z Adresu API) |
| Organizacja | `ORGANIZATION_ID` | select | `''` |
| Język ofert | `LANGUAGE` | select | `pl` |
| Tryb testowy | `TEST_MODE` | checkbox | wyłączony |

Domyślne adresy wskazują na środowisko stage. Pole **Organizacja** blokuje wybraną wartość specjalną `disabled` (`Settings::DISABLED_SENTINEL`) — ustawienie jej wyłącza całą integrację (`Settings::is_disabled()`), traktowane jako świadome wyłączenie, nie jako brak konfiguracji. Pole **Język ofert** jest wyszarzane, gdy filtr `inpost_vh_supported_api_languages` zwraca tylko jeden język — dziś API akceptuje wyłącznie `pl`, mimo że specyfikacja `Accept-Language` przewiduje `pl|en|ua`.

Token URL i adres organizacji są wyprowadzane automatycznie: token = (`AUTH_URL` bez `/authorize`) + `/token`; organizacje = (`API_URL` bez `/inpsa`) + `/organizations` (zasób organizacji leży w katalogu głównym API hosta, nie pod `/inpsa/v1`).

### Oferty

Pola: Automatyczna synchronizacja (`AUTO_SYNC`, domyślnie włączona — oznacza oferty do wysłania po zmianie produktu), Podpowiedzi z katalogu InPost (`PRODUCTIZATION`, domyślnie włączone), Podpowiedzi po nazwie (`HINT_NAME_FALLBACK`, domyślnie włączone — przy produkcie bez EAN podpowiedź kategorii szuka po nazwie produktu), Dopuść ofertę bez EAN (`ALLOW_ALT_IDENTIFICATION`, domyślnie wyłączone — bez EAN publikacja jest domyślnie blokowana), Alternatywny adres bazowy zdjęć (`IMAGE_BASE_URL`), Sprawdzaj dostępność zdjęć (`PROBE_IMAGES`), Domyślny czas wysyłki w dniach (`SHIPPING_TIME`, 0–365, domyślnie 2), Domyślna polityka zwrotów/reklamacji (`RETURN_POLICY`, `COMPLAINT_POLICY`).

Od 1.1: Atrybuty podpowiedzi po nazwie (`HINT_ATTRIBUTE_BY_NAME`, domyślnie włączone — atrybut podpowiedzi, którego identyfikator nie występuje w kategorii oferty, jest dopasowywany po znormalizowanej nazwie z lokalnej tabeli atrybutów) i Czas pamiętania podpowiedzi (`HINT_CACHE_TTL`, sekundy, 0–2592000, domyślnie 86400; 0 wyłącza cache). Odpowiedzi katalogu (trafienia i chybienia) leżą w tabeli `product_hint_cache`, wygasłe wiersze usuwa job housekeeping.

Ustawienia techniczne bez własnych pól na ekranie, egzekwowane przez `Settings::bounds()` przy każdym odczycie: liczba prób wysyłki (`SEND_MAX_ATTEMPTS`, 1–10, domyślnie 3), maks. liczba ponowień komendy tworzenia (`CREATE_MAX_RETRIES`, 0–10, domyślnie 3), limit odpytywania (`POLL_LIMIT`, 1–500, domyślnie 50), budżet czasowy odpytywania w sekundach (`POLL_TIME_BUDGET`, 5–120, domyślnie 30), limit resynchronizacji (`RESYNC_LIMIT`, 1–500, domyślnie 50), rozmiar wsadu (`BATCH_SIZE`, 1–100, domyślnie 100), limit „brudnej” serii (`DIRTY_BURST_LIMIT`, 100–100000, domyślnie 2000), domyślna jednostka/ilość magazynowa (`DEFAULT_STOCK_UNIT`=`UNIT`, `DEFAULT_STOCK_QUANTITY`=1, 0–1000000).

### Ceny InPost (od 1.1)

| Pole | Klucz | Wartości | Domyślnie |
|---|---|---|---|
| Cena bazowa | `PRICE_SOURCE` | `active` (z promocją) / `regular` | `active` |
| Zmiana ceny (%) | `PRICE_PERCENT` | -90…500, przecinek lub kropka; błędna wartość nie jest zapisywana | `0` |
| Zaokrąglenie | `PRICE_ROUNDING` | `none` / `x99` (końcówka ,99) / `integer` (pełne złote) | `none` |

Cenę liczy `OfferPriceResolver`; integracje mogą ją zmienić filtrem `inpost_vh_offer_price`. Oferta z ręczną ceną (`price_mode = manual`, kolumna `manual_price` w `offer_price`) jest pomijana przy przeliczeniu. Zmiana ustawień przelicza oferty z ceną automatyczną: pierwszą partię synchronicznie, resztę zadaniem w tle; do InPost trafiają tylko oferty, których cena się zmieniła.

### Mapowanie pól produktu

12 pól oferty (`Settings::mappable_fields()`: nazwa, opis, marka, model, super model, SKU, EAN, numer producenta, szerokość, wysokość, długość, waga), każde z osobnym selectem źródła danych produktu WooCommerce. Zapis do osobnej opcji `inpost_vh_field_map` (`Settings::FIELD_MAP_OPTION`), rejestrowanej w tej samej grupie ustawień co reszta formularza — tak, by jeden submit zapisywał oba. Wartość nieznana sanitizerowi (np. źródło wskazujące na nieistniejącą już taksonomię) jest odrzucana z komunikatem ostrzegawczym, a nie po cichu zapisywana jako martwe mapowanie.

### Producent i GPSR

Dane domyślne producenta dla nowych ofert (nazwa, adres, telefon, e-mail, strona WWW) oraz pola wymagane przez rozporządzenie GPSR: numer partii (`GPSR_BATCH_NUMBER`), oznaczenie CE (`GPSR_CE_MARKING`, checkbox), informacje o bezpieczeństwie (`GPSR_SAFETY_INFORMATION`), wyłączenie z obowiązku GPSR dla produktów wprowadzonych do obrotu przed 13.12.2024 (`GPSR_DOES_NOT_REQUIRE_INFO`).

### Zamówienia

- **Klienci** (`CUSTOMER_MODE`): `link_existing` (domyślnie — podłącz istniejące konto po e-mailu, w przeciwnym razie zamówienie gościa), `guest` (zawsze gość), `create` (twórz nowe konta).
- **Podatki** (`TAX_MODE`): `none` (domyślnie — kwota z marketplace jest nadrzędna, bez wyliczania podatku) albo `shop_rates` (wg stawek sklepu — InPost nie przekazuje rozbicia podatkowego, więc ta opcja ma sens tylko gdy klasy podatkowe produktów odpowiadają temu, co naliczył marketplace).
- **Stany magazynowe** (`REDUCE_STOCK`, domyślnie włączone) — zmniejszaj stan przy imporcie zamówienia.

Techniczne, bez pola na ekranie: rozmiar strony/maks. liczba stron listowania zamówień (`ORDERS_PAGE_SIZE` 1–30 — maksimum API, domyślnie 30; `ORDERS_MAX_PAGES` 1–100, domyślnie 10).

### E-maile transakcyjne

Dotyczy wyłącznie zamówień z InPost — zwykłe zamówienia sklepu są nietknięte. Blokowanie e-maili (`DISABLE_EMAILS`, domyślnie **włączone**), lista blokowanych wiadomości WooCommerce (`DISABLED_EMAIL_IDS`, domyślnie: `customer_on_hold_order`, `customer_processing_order`, `customer_completed_order`, `customer_refunded_order`, `customer_invoice`, `customer_note`), logowanie każdej zablokowanej wiadomości (`LOG_SUPPRESSED`, domyślnie włączone). E-maile administracyjne (`new_order`, `cancelled_order`, `failed_order`) pozostają domyślnie **włączone** — sklep musi wiedzieć o sprzedaży. E-maile `customer_reset_password` i `customer_new_account` nigdy nie są blokowane ani pokazywane na liście (`EmailControl::NEVER_SUPPRESS`; blokada dotyczy komunikacji o zamówieniu, nie dostępu do konta). Decyzja jest podejmowana per zamówienie (`OrderImporter::META_MARKETPLACE`), nie globalnie.

### Harmonogramy

Godzina uruchamiania zadań dobowych (`CRON_DAILY_HOUR`, 0–23, domyślnie **02:00** jak w crontabie Magento) — każde zadanie ustawione na „raz na dobę” startuje codziennie o tej pełnej godzinie w strefie czasowej witryny (WordPress → Ustawienia → Ogólne). Poniżej pola generowane z rejestru zadań Action Schedulera (patrz [diagnostics.md](diagnostics.md) i sekcja „Zadania cykliczne” poniżej) — dla każdego zadania osobny checkbox „Włączone” i select częstotliwości (wybór z ustalonej listy interwałów w sekundach: 3 min, 5 min, 10 min, 15 min, 30 min, 1 h, 6 h, 12 h, 24 h).

### Diagnostyka

Rozszerzone logowanie (`EXTENDED_LOGS`, domyślnie wyłączone) — zapisuje treść zapytań i odpowiedzi API; ostrzeżenia i błędy są logowane zawsze niezależnie od tego ustawienia. Sekcja linkuje wprost do WooCommerce → Status → Logi.

## Zadania cykliczne (harmonogram)

Zarejestrowane przez `src/Scheduler/Scheduler.php` w grupie Action Schedulera `inpost-vonhalsky`:

| Zadanie | Hook | Domyślny interwał |
|---|---|---|
| Synchronizacja kategorii i atrybutów | `inpost_vh_sync_categories` | 24 h (codziennie o godzinie zadań dobowych) |
| Synchronizacja zdarzeń — strumień ofert | `inpost_vh_sync_events` (`stream=offer_event`) | 5 min |
| Synchronizacja zdarzeń — strumień zamówień | `inpost_vh_sync_events` (`stream=order_event`) | 5 min (dzieli ustawienie z powyższym) |
| Synchronizacja zamówień | `inpost_vh_sync_orders` | 10 min |
| Wysyłka zmienionych ofert | `inpost_vh_sync_updated_offers` | 5 min |
| Sprawdzanie statusu komend | `inpost_vh_poll_commands` | 3 min |
| Odświeżanie najstarszych ofert | `inpost_vh_refresh_stale_offers` | 5 min |
| Porządkowanie | `inpost_vh_housekeeping` | 24 h (codziennie o godzinie zadań dobowych) |

Zadania z krótszym interwałem mają harmonogram interwałowy: kolejne uruchomienie przypada interwał po zakończeniu poprzedniego. Zadanie ustawione na 24 h ma harmonogram cron (`as_schedule_cron_action`) uruchamiany codziennie o skonfigurowanej godzinie, więc nie przesuwa się o opóźnienie kolejki ani czas trwania zadania. Action Scheduler liczy cron w UTC, dlatego wtyczka zapisuje odpowiednik godziny lokalnej w UTC i przestawia akcję, gdy zmieni się przesunięcie strefy witryny (zmiana czasu, zmiana strefy). W dniu, w którym zmiana czasu pomija skonfigurowaną godzinę, zadanie startuje o pierwszej godzinie lokalnej po przeskoku.

`Scheduler::sync_all()` **rekoncyliuje**, nie planuje na ślepo: porównuje harmonogram zaplanowanej akcji (interwał albo godzinę startu zadania dobowego) z konfiguracją i przepisuje tylko przy rozbieżności, a zadania, którego instancja właśnie się wykonuje, nie rusza, więc aktywacja/zapis ustawień nie mnoży duplikatów zadań cyklicznych. Każde zlecenie jest też deduplikowane (`as_has_scheduled_action`) przed dodaniem.

## Mapowanie sekcja → źródło

| Sekcja | Plik źródłowy |
|---|---|
| Panel stanu połączenia | `src/Admin/Screen/SettingsScreen.php` (`render_connection_panel`), `src/Admin/Ajax/ConnectionAjax.php` |
| Przepływ OAuth2/PKCE | `src/Auth/OAuth2Service.php`, `src/Auth/Rest/CallbackController.php`, `src/Auth/ConnectionManager.php`, `src/Admin/Post/AuthActions.php`, `src/Db/Schema.php` (tabela `oauth_state`) |
| Szyfrowanie sekretów | `src/Config/Secrets.php` |
| Wszystkie sekcje/pola ustawień | `src/Admin/Screen/SettingsScreen.php::sections()`, `src/Config/Settings.php` (stałe, `defaults()`, `bounds()`), `src/Config/SettingsSanitizer.php` |
| Mapowanie pól produktu | `src/Config/Settings.php` (`mappable_fields()`, `field_map()`), `src/Mapping/ShopAttributeProvider.php` |
| E-maile transakcyjne | `src/Emails/EmailControl.php` |
| Zadania cykliczne | `src/Scheduler/Scheduler.php` |
