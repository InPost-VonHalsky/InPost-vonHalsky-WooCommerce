# Panel administracyjny

Wtyczka dodaje własne, górnopoziomowe menu **InPost** (ikona `dashicons-store`, pozycja 56) w panelu WordPressa. Rejestracja: `src/Admin/Menu.php`. Podstrony nie są zaszyte na sztywno w klasie menu — każdy ekran deklaruje się sam przez filtr `inpost_vh_admin_pages`, więc `Menu` nie musi znać żadnego konkretnego ekranu.

> [ZRZUT EKRANU 1] Strona główna „InPost” (`admin.php?page=inpost-vh`) z listą podstron.

## Strona główna menu

`Menu::render_landing()` renderuje realną stronę (nie przekierowanie — przekierowanie z rendera strony admina zdarzałoby się po rozpoczęciu wysyłania treści) z listą wszystkich zadeklarowanych, niewidocznych (`hidden`) i dostępnych dla bieżącego użytkownika podstron, posortowanych wg `order`. Lista jest budowana z tych samych deklaracji co menu, więc nie może wskazywać na nieistniejący ekran.

## Lista podstron (w kolejności `order`)

| Podstrona | Slug | `order` | Widoczna w menu | Plik |
|---|---|---|---|---|
| Oferty | `inpost-vh-offers` | 10 | tak | `src/Admin/Screen/OffersScreen.php` |
| Oferta (edycja pojedynczej) | `inpost-vh-offer-edit` | 11 | nie (`hidden`) | `src/Admin/Screen/OfferFormScreen.php` |
| Zamówienia | `inpost-vh-orders` | 20 | tak | `src/Admin/Screen/OrdersScreen.php` |
| Mapowanie kategorii | `inpost-vh-category-mapping` | 30 | tak | `src/Admin/Screen/CategoryMappingScreen.php` |
| Mapowanie atrybutów | `inpost-vh-attribute-mapping` | 40 | tak | `src/Admin/Screen/AttributeMappingScreen.php` |
| Zdarzenia | `inpost-vh-events` | 50 | tak | `src/Admin/Screen/EventsScreen.php` |
| Ustawienia | `inpost-vh-settings` | 90 | tak | `src/Admin/Screen/SettingsScreen.php` |
| Status integracji | `inpost-vh-status` | 95 | tak | `src/Admin/Screen/StatusScreen.php` |
| Wystaw produkty na InPost | `inpost-vh-bulk-list` | — | nie (`hidden`, dostępna z listy produktów) | `src/Admin/Product/BulkListing.php` |
| Edycja atrybutów ofert (od 1.1) | `inpost-vh-bulk-attributes` | 12 | nie (`hidden`, akcja masowa **Edit attributes** na liście ofert) | `src/Admin/Screen/BulkAttributeScreen.php` |

Zamówienia zaimportowane z marketplace są dodatkowo widoczne na standardowej liście zamówień WooCommerce (oznaczone metadanymi jako zamówienia marketplace przez `OrderImporter`).

## Zamówienia (`OrdersScreen`)

Lista zamówień pobranych z InPost (tabela `{prefix}inpost_order`) z filtrem statusu, wyszukiwarką i stronicowaniem; kolumny: ID InPost, Status, Kupujący, E-mail, Pozycje, Wartość, Utworzono. Ekran tylko wyświetla dane — nie wysyła do InPost żadnych poleceń. InPost sam akceptuje opłacone zamówienia (`CREATED` → `ACCEPTED` zwykle w ciągu minuty), a nieopłacone po 12 godzinach ustawia na `REJECTED`; polecenia akceptacji i odrzucenia zamówienia w statusie `CREATED` InPost odrzuca, dlatego wtyczka ich nie oferuje. Zamówienie trafia do WooCommerce, gdy synchronizacja albo zdarzenie zobaczy je jako `ACCEPTED`.

InPost przekazuje dane kupującego (obiekt `customer`) dopiero po opłaceniu i akceptacji zamówienia, więc zamówienia `CREATED` i `REJECTED` nie mają nazwy ani e-maila kupującego; zamiast pustych kolumn Kupujący i E-mail lista pokazuje wtedy jedną komórkę z wyjaśnieniem.

Kolumna Status i filtr statusu pokazują czytelną nazwę; w kolumnie pod nazwą widać też surowy kod API (do porównania z API i zdarzeniami), a podpowiedź (`title`) wyjaśnia znaczenie. Etykiety są zdefiniowane w `src/Orders/OrderStatus.php`:

| Kod API | Etykieta | Znaczenie |
|---|---|---|
| `CREATED` | Oczekuje na płatność | Nowe zamówienie; InPost zaakceptuje je automatycznie po opłaceniu, a nieopłacone po 12 godzinach anuluje. |
| `ACCEPTED` | Zaakceptowane | Opłacone i zaakceptowane przez InPost; trafia do WooCommerce. |
| `REFUSED` | Odrzucone przez sprzedawcę | Odrzucone przez sprzedawcę. |
| `REJECTED` | Anulowane przez InPost | Ustawiane przez system InPost: nieopłacone w ciągu 12 godzin albo odrzucone z przyczyn technicznych lub biznesowych. |
| `CANCELED` (starsze dane: `CANCELLED`) | Anulowane przez kupującego | Anulowane przez kupującego. |
| `PAID`, `SENT`, `DELIVERED`, `COMPLETED`, `REFUNDED` | Opłacone, Wysłane, Dostarczone, Zakończone, Zwrócone | Statusy ze starszych odpowiedzi API, nadal rozpoznawane. |

Nieznany lub pusty status jest pokazywany jako sam kod.

## Ustawienia (`SettingsScreen`)

Opisane szczegółowo w [configuration.md](configuration.md). W skrócie: panel stanu połączenia OAuth2 na górze, poniżej standardowy formularz WordPress Settings API z ośmioma sekcjami (Połączenie, Oferty, Mapowanie pól produktu, Producent i GPSR, Zamówienia, E-maile transakcyjne, Harmonogramy, Diagnostyka).

> [ZRZUT EKRANU 2] Ekran Ustawienia — panel stanu połączenia u góry formularza.
> [ZRZUT EKRANU 3] Ekran Ustawienia — pozostałe sekcje formularza (przewinięty widok).

## Status integracji (`StatusScreen`)

Opisany szczegółowo w [diagnostics.md](diagnostics.md).

> [ZRZUT EKRANU 4] Ekran Status — podsumowanie, przyciski akcji, tabela kontroli i historia synchronizacji.

## Oferty (`OffersScreen`)

Lista ofert oparta o `WP_List_Table` (`src/Admin/Table/OfferTable.php`). Formularz listy postuje z powrotem na ten sam ekran, a nie na `admin-post.php` — selektor akcji masowych `WP_List_Table` nazywa się `action`, czyli tak samo jak parametr, na którym routuje `admin-post.php`; obsługa akcji masowych następuje więc na `admin_init` (priorytet 20), zanim cokolwiek zostanie wyrenderowane, żeby przekierowanie po wykonaniu akcji było jeszcze możliwe. Pojedyncze akcje na wierszu (np. wyślij ponownie, anuluj) obsługuje `src/Admin/Post/OfferActions.php`.

Bez wybranego sortowania lista pokazuje najnowsze oferty na górze, więc świeżo utworzona oferta (np. wersja robocza z masowego wystawiania) jest na początku listy, a nie pod wszystkimi już zsynchronizowanymi.

**Wyślij** (akcja na wierszu) i **Wyślij do InPost** (akcja masowa) to jawna decyzja merchanta o publikacji zaznaczonych ofert, więc działają również na wersjach roboczych: gdy walidacja przechodzi, oznaczenie wersji roboczej jest zdejmowane i oferta zostaje wysłana; gdy walidacja blokuje wysyłkę, oferta pozostaje bez zmian (nadal robocza, nic nie wysłano), a komunikat wymienia błędy blokujące. Wysyłka automatyczna (resynchronizacja, ponowienia komend) oraz `wp inpost-vh send-offers` nadal pomijają wersje robocze.

> [ZRZUT EKRANU 5] Ekran Oferty — lista z kolumnami statusu i akcjami masowymi.

### Usuwanie oferty

Akcja **Usuń lokalnie** usuwa tylko rekord w sklepie. API InPost nie ma endpointu twardego usuwania oferty — udostępnia zamknięcie i wznowienie. Aby wyłączyć ofertę ze sprzedaży w InPost, użyj akcji **Zamknij**.

## Oferta — edycja (`OfferFormScreen`)

Ukryta podstrona (nieobecna w menu), otwierana z linku w liście ofert; formularz edycji pojedynczej oferty. Obsługę zapisu realizuje `src/Admin/Post/OfferFormActions.php`.

- **Zapisz** tylko zapisuje formularz. Nic nie jest wysyłane do InPost, a komunikat mówi to wprost i wskazuje przycisk „Zapisz i wyślij do InPost”.
- **Zapisz i wyślij do InPost** zapisuje formularz, a potem wysyła ofertę według tej samej reguły co **Wyślij** na liście: wersja robocza zostaje opublikowana (oznaczenie robocze zdjęte) bez osobnego kroku „oznacz jako gotową”. Jeśli walidacja blokuje wysyłkę, dane i tak są zapisane, oferta pozostaje niewysłana (i robocza, jeśli była) a komunikat wymienia błędy blokujące; pełna lista jest w panelu walidacji nad formularzem.

Edytowalna sekcja **Instrukcje / Manuals** pozwala dodać, zmienić i usunąć maksymalnie 20 instrukcji; puste wiersze są pomijane, kolejność jest zachowana, a walidacja tytułów i adresów jest pokazywana przed wysyłką.

## Mapowanie kategorii (`CategoryMappingScreen`)

Łączy kategorie produktów WooCommerce z liśćmi drzewa kategorii InPost. Dwie części ekranu: lista już zmapowanych powiązań oraz edytor pojedynczego mapowania. Edytor kategorii InPost jest sterowany wyszukiwaniem tekstowym, a nie wyłącznie renderowanym drzewem — przy tysiącach kategorii wpisanie kilku liter jest szybsze niż rozwijanie kilku poziomów zagnieżdżenia — ale przeglądanie drzewa jest też dostępne, gdy merchant nie zna nazwy. Ekran odmawia bycia użytecznym, dopóki katalog kategorii nie zostanie zsynchronizowany, i mówi to wprost zamiast pokazywać pusty, niewyjaśniony formularz.

> [ZRZUT EKRANU 6] Ekran Mapowanie kategorii — lista powiązań + edytor wyszukiwania.

## Mapowanie atrybutów (`AttributeMappingScreen`)

Mapuje atrybuty InPost na dane produktu WooCommerce, per kategoria. Lista kategorii jest sortowana od najgorszych — kategorie z niezmapowanymi atrybutami **wymaganymi** na górze, bo niezmapowany wymagany atrybut jest tym, co realnie blokuje publikację oferty. Zawiera funkcję „kopiuj z kategorii” — wiele pokrewnych kategorii (np. odzieżowych) chce tego samego mapowania koloru/rozmiaru, a bez kopiowania ręczne mapowanie dziesiątek podobnych kategorii byłoby niepraktyczne.

> [ZRZUT EKRANU 7] Ekran Mapowanie atrybutów — lista kategorii posortowana wg braków + edytor.

## Wystaw produkty na InPost (`BulkListing`)

Nie jest osobną pozycją menu — uruchamia się jako akcja masowa (`inpost_vh_list_on_inpost`) z listy produktów WooCommerce (Produkty → zaznacz → Akcje masowe). Prowadzi na ekran pośredni (interstitial), który dla każdego wybranego produktu pokazuje, co się z nim stanie (walidacja wstępna, `Offer\ProductPreValidation`) — celowo nie jest to „jeden klik”, bo bezpośrednie tworzenie albo generowałoby setki wersji roboczych nieprzechodzących walidacji, albo odrzucałoby całą partię z powodu jednego złego produktu. Samo tworzenie jest kolejkowane w Action Schedulerze w partiach po 20 produktów (`BulkListing::BATCH`) — nie w jednym żądaniu HTTP. Podgląd pre-walidacji jest ograniczony do 300 produktów na jedno wczytanie strony (`BulkListing::MAX_PREVIEW`).

> [ZRZUT EKRANU 8] Ekran pośredni „Wystaw produkty na InPost” z podsumowaniem wyniku walidacji na produkt.

## Ekrany i okna dodane w 1.1

- **Edycja atrybutów ofert** (`BulkAttributeScreen`, `inpost-vh-bulk-attributes`) — akcja masowa `edit_attributes` na liście ofert (`OfferActions::handle_bulk()`) zapisuje zaznaczenie (do 200 ofert) w transiencie użytkownika na 1 h i przekierowuje z tokenem. Formularz „Preview changes” postuje na ten sam ekran (nonce `inpost_vh_bulk_attributes_preview`), plan liczy `BulkAttributeEditService::plan()`; „Apply” idzie do `admin-post.php?action=inpost_vh_bulk_attributes_apply` (`src/Admin/Post/BulkAttributeActions.php`). Zrzuty: `docs/img/user-guide/08-04-edycja-atrybutow.png`, `08-05-podglad-zmian-atrybutow.png`.
- **Mapowanie wartości na słownik** — widok ekranu mapowania atrybutów (`inpost-vh-attribute-mapping&category=<id>&values=<attribute_id>`), zapis przez `admin-post.php?action=inpost_vh_save_value_map` (`MappingActions`), dane w tabeli `attribute_value_map`.
- **Zmiana kategorii oferty** — okno w formularzu oferty (`assets/admin/js/offer-category.js`), wyszukiwanie przez `wp_ajax_inpost_vh_category_search`, podgląd atrybutów przez `wp_ajax_inpost_vh_offer_category_preview` (`OfferCategoryAjax`), zapis razem z formularzem oferty.
- **Uzupełnij z katalogu InPost** — panel w formularzu oferty (`assets/admin/js/offer-hint.js`), AJAX `inpost_vh_offer_hint_search` i `inpost_vh_offer_hint_apply` (`OfferHintAjax`).
- **Ceny InPost** — nowa sekcja ekranu ustawień (`inpost_vh_prices`), pole „InPost price” (automatyczna/ręczna) w sekcji danych produktu formularza oferty.

## Testy połączenia i akcje AJAX/admin-post

- **Połącz z InPost / Połącz ponownie / Rozłącz** — cele `admin-post.php` obsługiwane przez `src/Admin/Post/AuthActions.php` (kolejność każdego handlera: uprawnienie → nonce → praca → przekierowanie → `exit`).
- **Testuj połączenie** / **Testuj API** — endpointy AJAX z `src/Admin/Ajax/ConnectionAjax.php`; pierwszy tylko sprawdza, czy da się uzyskać token dostępu, drugi wykonuje najtańsze prawdziwe uwierzytelnione zapytanie do API (rozróżnienie ma znaczenie diagnostyczne: mówi, która połowa jest zepsuta). Żadna odpowiedź nigdy nie zawiera tokenu, nawet skróconego podglądu.
- **Odśwież listę organizacji** — `admin-post.php?action=inpost_vh_refresh_organizations`, `AuthActions::refresh_organizations()`.

## Uprawnienia

Wszystkie ekrany wymagają capability zdefiniowanej w `src/Support/Security::CAP` (sprawdzanej przez `Security::require_cap()` na starcie każdego rendera).

## Mapowanie sekcja → źródło

| Sekcja | Plik źródłowy |
|---|---|
| Menu i strona główna | `src/Admin/Menu.php` |
| Ustawienia | `src/Admin/Screen/SettingsScreen.php` |
| Status | `src/Admin/Screen/StatusScreen.php` |
| Oferty | `src/Admin/Screen/OffersScreen.php`, `src/Admin/Table/OfferTable.php`, `src/Admin/Post/OfferActions.php` |
| Oferta — edycja | `src/Admin/Screen/OfferFormScreen.php`, `src/Admin/Post/OfferFormActions.php` |
| Mapowanie kategorii | `src/Admin/Screen/CategoryMappingScreen.php`, `src/Admin/Table/CategoryMappingTable.php` |
| Mapowanie atrybutów | `src/Admin/Screen/AttributeMappingScreen.php` |
| Wystaw produkty na InPost | `src/Admin/Product/BulkListing.php` |
| Edycja atrybutów ofert | `src/Admin/Screen/BulkAttributeScreen.php`, `src/Admin/Post/BulkAttributeActions.php`, `src/Offer/BulkAttributeEditService.php` |
| Akcje połączenia | `src/Admin/Post/AuthActions.php`, `src/Admin/Ajax/ConnectionAjax.php` |
| Uprawnienia | `src/Support/Security.php` |
