# Instalacja

## Wymagania

Zadeklarowane w nagłówku pliku głównego wtyczki (`inpost-vonhalsky.php`) i egzekwowane przez `src/Requirements.php`:

| Wymaganie | Minimalna wersja | Sprawdzane przez |
|---|---|---|
| PHP | 8.1 | `Requirements::check_php()` |
| WordPress | 6.5 | `Requirements::check_wp()` |
| WooCommerce | 8.0 (aktywne) | `Requirements::check_woocommerce()` |
| Action Scheduler | dostarczany przez WooCommerce | `Requirements::check_action_scheduler()` |
| Rozszerzenia PHP | `curl`, `json`, `mbstring`, `openssl` | `Requirements::check_extensions()` |

Nagłówek pliku głównego zawiera też `Requires Plugins: woocommerce` — WordPress od 6.5 sam odmówi aktywacji, jeśli WooCommerce nie jest zainstalowane (niezależnie od kontroli z `Requirements`).

`openssl` jest wymagany, ponieważ szyfrowanie zapisanego sekretu klienta (`src/Config/Secrets.php`) korzysta z AES-256-GCM przez OpenSSL, gdy `sodium` (preferowany, XChaCha20-Poly1305) jest niedostępny w środowisku PHP. `sodium` nie jest twardym wymaganiem.

**Wtyczka nigdy nie fatalizuje** przy brakującej zależności (`Requirements::render_notice()`): brakujące wymaganie skutkuje komunikatem administracyjnym (`notice-error`) i cichym niewystartowaniem integracji, a nie białym ekranem sklepu.

### Zgodność z HPOS

`inpost-vonhalsky.php` deklaruje zgodność z magazynem zamówień opartym na własnych tabelach (HPOS — High-Performance Order Storage) przez hook `before_woocommerce_init`:

```php
add_action( 'before_woocommerce_init', function (): void {
    if ( class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
        \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility(
            'custom_order_tables', __FILE__, true
        );
    }
} );
```

Wtyczka działa poprawnie zarówno z HPOS włączonym, jak i z klasycznymi tabelami postów — ekran diagnostyki (Status) raportuje, który tryb jest aktywny (`Support/Health.php`, kontrola `hpos`).

## Instalacja z paczki

1. Skopiuj katalog wtyczki do `wp-content/plugins/inpost-vonhalsky` (lub zainstaluj jako ZIP przez ekran Wtyczki → Dodaj nową).
2. Aktywuj wtyczkę **po** aktywacji WooCommerce.
3. Przy pierwszej aktywacji uruchamiany jest `Db\Activator::activate()` (hook `register_activation_hook`), który tworzy 21 własnych tabel bazy danych opisanych w `src/Db/Schema.php` (`Schema::install()`, oparte na `dbDelta()`).
4. Przy dezaktywacji `Db\Deactivator::deactivate()` **nie usuwa** danych ani tabel — tylko czyści zaplanowane zadania Action Schedulera z grupy `inpost-vonhalsky`.

## Budowanie z paczki deweloperskiej (Composer)

Repozytorium źródłowe wymaga zbudowania zależności produkcyjnych przed wdrożeniem:

```bash
composer install
composer build
```

`composer build` (patrz `composer.json`, `scoper.inc.php`) tworzy katalog `vendor-prefixed/` z zależnościami produkcyjnymi (SDK InPost, Guzzle, interfejsy PSR, `league/oauth2-client`) przeskopowanymi (PHP-Scoper) do przestrzeni nazw `Inpost\VonHalsky\Vendor\`, aby nie kolidowały z kopiami tych samych bibliotek w innych wtyczkach.

Katalog `vendor/` zawiera **wyłącznie** Action Scheduler i celowo NIE jest prefiksowany — WooCommerce dostarcza własną kopię, a loader Action Schedulera świadomie obsługuje najnowszą zarejestrowaną wersję w całej instalacji. Prefiksowana kopia zarejestrowałaby drugi, niewidoczny scheduler z własnymi tabelami, którego akcje nigdy nie zostałyby wykonane przez główny runner (patrz komentarz w `inpost-vonhalsky.php`, sekcja „Autoloaders”).

Plik główny ładuje najpierw `vendor-prefixed/autoload.php`, a w razie jego braku — `vendor/autoload.php`. Ekran Status (`Support/Health.php`, kontrola `sdk`) wprost mówi, gdy SDK jest w wersji nieprefiksowanej („uruchom composer build przed wydaniem”) albo całkowicie brakuje.

## Odinstalowanie

`uninstall.php` uruchamia się wyłącznie po jawnym „Usuń” z ekranu Wtyczki (nigdy przy dezaktywacji). Usuwanie danych integracji jest **opt-in**, ponieważ mapowania kategorii/atrybutów i historia ofert wymagały realnej pracy merchanta i nie da się ich odtworzyć z API.

Zawsze usuwane (niezależnie od zgody na usunięcie danych):

- wszystkie zaplanowane akcje z grupy Action Schedulera `inpost-vonhalsky` (`as_unschedule_all_actions`),
- uprawnienia dodane przez wtyczkę (`Support\Security::remove_caps()`),
- poświadczenia: opcje z zaszyfrowanym Client Secret i tokenami OAuth2,
- transiency i blokady z prefiksami `_transient_inpost_vh_`, `_transient_timeout_inpost_vh_`, `inpost_vh_lock_`.

Usuwane tylko po opt-in — ustawienie opcji `inpost_vh_delete_data_on_uninstall` na `'1'` **lub** zdefiniowanie stałej `INPOST_VH_DELETE_DATA_ON_UNINSTALL` jako prawdziwej przed usunięciem wtyczki:

- pozostałe opcje konfiguracyjne wtyczki,
- wszystkie 21 tabel własnych (`Db\Schema::drop_all()`).

Na multisite pętla wykonuje powyższe dla każdej witryny sieci.

## Mapowanie sekcja → źródło

| Sekcja | Plik źródłowy |
|---|---|
| Wymagania | `inpost-vonhalsky.php` (nagłówek, L4-L20), `src/Requirements.php` |
| HPOS | `inpost-vonhalsky.php` (L91-L108) |
| Instalacja z paczki, tabele | `inpost-vonhalsky.php` (L135-L136), `src/Db/Schema.php`, `src/Db/Activator.php`, `src/Db/Deactivator.php` |
| Budowanie / Composer | `composer.json`, `scoper.inc.php`, `inpost-vonhalsky.php` (L46-L88), `src/Support/Health.php` (kontrola `sdk`) |
| Odinstalowanie | `uninstall.php` |
