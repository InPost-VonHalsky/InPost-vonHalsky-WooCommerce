# WP-CLI

## Dostępność

Wtyczka rejestruje dziesięć komend pod nazwą `inpost-vh`, gdy działa WP-CLI. Rejestracja jest wykonywana w `src/Providers.php`; komendy nie są dostępne w zwykłym żądaniu HTTP. Składnia i opcje poniżej odpowiadają aktualnym klasom komend w `src/Cli/`.

Każda komenda kończy się kodem 0 po pomyślnym wykonaniu. `WP_CLI::error()` kończy proces niezerowym kodem; dotyczy to między innymi błędnej opcji, braku konfiguracji, problemu synchronizacji, błędu walidacji lub nieudanej operacji API. Ostrzeżenia nie muszą oznaczać kodu niezerowego, ale `status` zwraca kod niezerowy, gdy najpoważniejszy test ma poziom błędu.

## Synchronizacja katalogu

### `sync-attributes`

Prowadzi synchronizację atrybutów i słowników InPost do zakończenia w jednym procesie. Bez `--restart` wznawia istniejący przebieg; po 20 iteracjach bez postępu kończy się błędem zamiast wykonywać nieskończoną pętlę.

Pierwsza synchronizacja (gdy w sklepie nie ma jeszcze żadnych atrybutów) pobiera atrybuty **wszystkich** kategorii końcowych InPost, najpierw zmapowanych. Przy pełnym katalogu to kilka tysięcy zapytań do API i kilkadziesiąt minut. Przerwana pierwsza synchronizacja przy kolejnym uruchomieniu znów jest pełna. Kolejne synchronizacje odświeżają tylko kategorie powiązane z kategoriami sklepu.

**Składnia:**

```text
wp inpost-vh sync-attributes [--restart] [--language=<language>]
```

| Opcja | Znaczenie |
|---|---|
| `--restart` | Anuluje bieżący przebieg i uruchamia nowy. |
| `--language=<language>` | Język nowego przebiegu; domyślnie język API z ustawień. |

**Przykłady:**

```bash
wp inpost-vh sync-attributes
wp inpost-vh sync-attributes --restart --language=pl
```

### `sync-categories`

Prowadzi synchronizację drzewa kategorii do zakończenia, a następnie śledzi automatycznie uruchomioną synchronizację atrybutów. `--restart` anuluje bieżący przebieg.

**Składnia:**

```text
wp inpost-vh sync-categories [--restart] [--language=<language>]
```

| Opcja | Znaczenie |
|---|---|
| `--restart` | Anuluje bieżący przebieg i uruchamia nowy. |
| `--language=<language>` | Język nowego przebiegu; domyślnie język API z ustawień. |

**Przykłady:**

```bash
wp inpost-vh sync-categories
wp inpost-vh sync-categories --restart
```

### `sync-events`

Opróżnia wybrany strumień zdarzeń do nadrobienia. Domyślnie przetwarza oba strumienie. Wartość `--stream` musi być dokładnie jedną z `offer`, `order` albo `both`; inna wartość kończy się błędem i kodem niezerowym.

**Składnia:**

```text
wp inpost-vh sync-events [--stream=<stream>]
```

| Opcja | Znaczenie |
|---|---|
| `--stream=offer` | Tylko zdarzenia ofert. |
| `--stream=order` | Tylko zdarzenia zamówień. |
| `--stream=both` | Oba strumienie; wartość domyślna. |

**Przykłady:**

```bash
wp inpost-vh sync-events
wp inpost-vh sync-events --stream=order
```

### `sync-orders`

Pobiera i importuje zamówienia marketplace. `--dry-run` wykonuje odczyt i pokazuje, co zostałoby zaimportowane, bez zapisu i importowania. Zamówienia w statusie `CREATED` czekają na płatność i są liczone jako `not_importable`. Inne opcje i argumenty pozycyjne są odrzucane.

**Składnia:**

```text
wp inpost-vh sync-orders [--dry-run]
```

| Opcja | Znaczenie |
|---|---|
| `--dry-run` | Tylko podgląd; nie zapisuje ani nie importuje zamówień. |

**Przykłady:**

```bash
wp inpost-vh sync-orders
wp inpost-vh sync-orders --dry-run
```

### `sync-organizations`

Odświeża listę organizacji z InPost i zgłasza liczbę znanych organizacji. Nie przyjmuje argumentów ani opcji.

**Składnia:**

```text
wp inpost-vh sync-organizations
```

**Przykład:**

```bash
wp inpost-vh sync-organizations
```

## Wysyłanie ofert

### `send-offer`

Wysyła jedną ofertę przez lokalny identyfikator oferty albo identyfikator produktu WooCommerce. `--dry-run` wykonuje walidację bez wysyłania. Należy podać dokładnie jeden z selektorów: `<offer_id>` lub `--product=<product_id>`.

**Składnia:**

```text
wp inpost-vh send-offer <offer_id> [--dry-run]
wp inpost-vh send-offer --product=<product_id> [--dry-run]
```

| Opcja | Znaczenie |
|---|---|
| `<offer_id>` | Lokalny identyfikator oferty; wzajemnie wyklucza się z `--product`. |
| `--product=<product_id>` | Wybiera najnowszą ofertę dla produktu WooCommerce. |
| `--dry-run` | Waliduje bez wysyłania. |

**Przykłady:**

```bash
wp inpost-vh send-offer 123
wp inpost-vh send-offer 123 --dry-run
wp inpost-vh send-offer --product=456
```

### `send-offers`

Wysyła wiele ofert albo wykonuje ich podgląd walidacji. Wymaga co najmniej jednego selektora: `--ids`, `--category`, `--status` lub `--all`. Każdy przebieg zbiorczy wyklucza oferty z lokalną flagą `is_draft`; status `DRAFT` oznacza gotową ofertę, która nie została jeszcze wysłana, więc `--status=DRAFT` jest prawidłowym filtrem. `--dry-run` nie wysyła ofert. Operacja rzeczywista pyta o potwierdzenie; `--yes` je pomija. Jeśli choć jedna oferta nie zostanie wysłana, komenda kończy się kodem niezerowym.

**Składnia:**

```text
wp inpost-vh send-offers (--ids=<ids>|--category=<inpost_category_id>|--status=<status>|--all) [--dry-run] [--yes]
```

| Opcja | Znaczenie |
|---|---|
| `--ids=<ids>` | Rozdzielana przecinkami lista lokalnych identyfikatorów ofert. |
| `--category=<inpost_category_id>` | Ogranicza wynik do ofert zmapowanych na kategorię InPost. |
| `--status=<status>` | Ogranicza wynik do statusu, np. `DRAFT`, `SENT` lub `CLOSED`; `DRAFT` oznacza gotowe, jeszcze niewysłane oferty. Lokalna flaga `is_draft` nadal je wyklucza. |
| `--all` | Wybiera wszystkie niebędące wersjami roboczymi oferty, opcjonalnie zawężone innym filtrem. |
| `--dry-run` | Waliduje dopasowane oferty bez wysyłania. |
| `--yes` | Pomija potwierdzenie rzeczywistego wysyłania. |

**Przykłady:**

```bash
wp inpost-vh send-offers --status=DRAFT --dry-run
wp inpost-vh send-offers --category=1234 --yes
wp inpost-vh send-offers --ids=12,13,14
```

## Odświeżanie ofert

### `refresh-offer`

Ponownie pobiera stan jednej oferty z InPost. Nie ma trybu `--dry-run`.

**Składnia:**

```text
wp inpost-vh refresh-offer <offer_id>
```

**Przykład:**

```bash
wp inpost-vh refresh-offer 123
```

### `refresh-offers`

Ponownie pobiera stan wielu ofert. Wymaga `--ids`, `--category`, `--status` albo `--all`; status `DRAFT` może wskazać gotowe, jeszcze niewysłane oferty, natomiast oferty z lokalną flagą `is_draft` są wykluczane przez wspólny filtr odświeżania. Nie ma trybu `--dry-run`; błędy pojedynczych odświeżeń powodują kod niezerowy.

**Składnia:**

```text
wp inpost-vh refresh-offers (--ids=<ids>|--category=<inpost_category_id>|--status=<status>|--all)
```

| Opcja | Znaczenie |
|---|---|
| `--ids=<ids>` | Rozdzielana przecinkami lista lokalnych identyfikatorów ofert. |
| `--category=<inpost_category_id>` | Ogranicza wynik do ofert zmapowanych na kategorię InPost. |
| `--status=<status>` | Ogranicza wynik do statusu, np. `SENT` lub `CLOSED`. |
| `--all` | Wybiera wszystkie niebędące wersjami roboczymi oferty. |

**Przykłady:**

```bash
wp inpost-vh refresh-offers --ids=12,13,14
wp inpost-vh refresh-offers --status=SENT
```

## Diagnostyka

### `status`

Pokazuje testy zdrowia integracji. Domyślnie sprawdza zapisane tokeny i konfigurację; `--probe` wykonuje dodatkowo rzeczywiste połączenie z API. `--verbose` dodaje kursory zdarzeń, ostatnie przebiegi synchronizacji i liczby zadań Action Scheduler. `--format` steruje formatem tabeli wyników. Wynik poziomu błędu kończy komendę kodem niezerowym.

**Składnia:**

```text
wp inpost-vh status [--probe] [--verbose] [--format=<format>]
```

| Opcja | Znaczenie |
|---|---|
| `--probe` | Wykonuje dodatkowe żądanie API. |
| `--verbose` | Pokazuje kursory, przebiegi i kolejkę. |
| `--format=table|json|csv|yaml` | Format wyników; domyślnie `table`. |

**Przykłady:**

```bash
wp inpost-vh status
wp inpost-vh status --probe --verbose --format=json
```

## Uwagi operacyjne

Komendy synchronizacji i operacje ofert mogą wykonywać wywołania API oraz pracę Action Scheduler przez dłuższy czas; uruchamiaj je z konta i ścieżki WordPressa, dla których normalnie działa WP-CLI. `wp action-scheduler run` pozostaje osobną komendą dostarczaną przez WooCommerce, nie komendą tej wtyczki.

## Mapowanie sekcji na kod

| Sekcja | Źródło |
|---|---|
| Rejestracja | `src/Providers.php` (`WP_CLI::add_command()`) |
| Synchronizacja katalogu | `src/Cli/AttributeSyncCommand.php`, `SyncCategoriesCommand.php`, `SyncEventsCommand.php` |
| Zamówienia i organizacje | `src/Cli/SyncOrdersCommand.php`, `SyncOrganizationsCommand.php` |
| Oferty | `src/Cli/SendOfferCommand.php`, `SendOffersCommand.php`, `RefreshOfferCommand.php`, `RefreshOffersCommand.php` |
| Diagnostyka | `src/Cli/StatusCommand.php` |
