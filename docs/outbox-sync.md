# Local-first sales and the PrestaShop outbox

Product rules: `docs/prd/venta-local-primero.md` (V1-V5, S1-S6, D1-D3, I1-I3).

## What happens at checkout

`POST /api/checkout` stores the whole sale in one local transaction:

- `order_meta` row with its local key `id`, the ticket code in `reference`
  (`A26000123`: terminal letter, two year digits, six digits) and `synced = 0`;
- the cash movement (`movement.order_id` points at the sale);
- the local stock decrement (it may go below zero);
- one `outbox` row (`type = sale`, `sequence = 1`, unique `request_id`).

The answer comes back at once with `order_id` (local), `reference`, `synced: false`,
`ps_order_id: null` and `stock_warnings` (one entry per line the local stock does not
cover: `line_index`, `product_id`, `id_product_attribute`, `requested`, `available`).
The ticket is printed and the drawer opened without waiting for PrestaShop.

The request carries the browser's `request_id` of the payment attempt (8 to 64 letters,
digits, `-` or `_`; PaymentModal keeps it across retries). A repeated request with the
same `request_id` stores nothing new and answers the sale already created, with
`replayed: true` (a fresh sale answers `replayed: false`). Any other `request_id` type
answers 422.

The sale screen names the products of `stock_warnings` after the sale ("Sin stock en el
TPV: <producto> — revisa el inventario") and marks, before paying, the lines with more
units than the local stock; neither blocks the sale (PRD V4).

A terminal without ticket letter, or a letter that used up its 999999 numbers of the
year, answers 422 with the cashier-facing message and stores nothing.

Still synchronous through PrestaShop, unchanged: native coupon checkout (PrestaShop
validates the coupon at that moment, PRD V5) and the new sale of an exchange (its
returned part already needs PrestaShop). Both are recorded as synced sales.

### Tickets of sales not uploaded yet

- `GET /api/ticket/sale/{order_id}/pdf` — PDF by the local id.
- `POST /api/ticket/reprint` with `{"order_id": 15}` — reprint by the local id; the
  order detail of the "Tickets → Cobrados" list reprints this way. A direct print marks
  `order_meta.printed` by the local id, also before the upload.
  `{"ps_order_id": ...}` and `GET /api/ticket/{ps_order_id}/pdf` keep working for
  uploaded sales and online orders.
- `GET /api/orders/search?q=A26000123` finds the sale before and after the upload
  (also by a different PrestaShop reference, `ps_reference`); the "Cobrados" list has
  this search box (PRD S6).
- When PrestaShop answered a reference other than the ticket code, reprints and PDFs
  show `Pedido web: XXXX` under `Ref: A26000123` (PRD S5). Other tickets are unchanged.

## Refunds and exchanges (PRD D1-D3)

Refunds and exchanges are done locally at once, also on sales not uploaded yet: the
credit note is numbered and printed, the cash moves and the local stock goes back up.
Their PrestaShop part is queued behind their sale:

- `refund` — the credit slip and restock of a refund of a TPV sale (`sequence` 2, 3…
  of its sale); its `ps_order_id` is read when it is sent, after the sale is `done`.
- `restock` — the restock of a refund without a ticket; it belongs to no sale
  (`order_id` NULL) and waits for nothing.

Refunds of online orders (no local sale) stay synchronous with PrestaShop.

Vouchers need PrestaShop (D3). When it cannot create one, the refund or exchange stores
nothing and answers 503
`{"error": "Sin conexión con PrestaShop: el vale no se puede crear ahora. Elige efectivo o tarjeta.", "code": "voucher_unavailable", "retry": false}`;
the request can be sent again with `voucher_fallback` naming another tender. Other
refund errors keep their status: 404 (not found), 409 (conflict, for example a refund
already in progress), 422 (validation); anything else is a retryable 502. A computer
not linked to a till answers 409 `{"code": "device_not_linked"}`.

## Upload to PrestaShop

`OutboxSync` sends each due row to the module's orders endpoint with
`reference` = ticket code (module 0.6.0). It runs:

1. once after the response of the request that queued the row (kernel.terminate);
2. every minute from cron, with or without the TPV open: the single scheduled task
   `tpv:cron` launches `tpv:sync:outbox` on every run:

```cron
* * * * * php bin/console tpv:cron --env=prod
```

In the crontab, run it from the project directory (for example
`* * * * * cd /path/to/VenPosTPV && php bin/console tpv:cron --env=prod`).
`tpv:sync:outbox` can still be run on its own.

Use the PHP binary of the deployment (for example `.runtime/php-8.5.12/bin/php`) and
the absolute project path. `--limit=N` caps the uploads of one run (default 100).
Overlapping runs are safe.

| Module answer | Outcome |
|---|---|
| 201 created, 200 `replayed: true` | `order_meta.ps_order_id` set, `synced = 1`, cash movement linked, row `done`. A different reference is kept in `ps_reference`. |
| network error, timeout, 401, 409 (reference busy), 5xx | row back to `pending`, retried after 1, 2, 5, 15, 30, then every 60 minutes; `last_error` kept |
| 404, 422 | row `incident` with `last_error`; the local sale and the cash are not touched |

Refund and restock rows follow the same table with the module's refund and restock
endpoints.

Rows of one sale upload in `sequence` order: a refund or exchange row waits until
its sale is `done`. A row is claimed by one process with a conditional UPDATE
(`pending` → `processing` with a claim token); a claim older than 5 minutes is taken
back (the module replays an order that already exists, so no duplicate is created).
Concurrent runs can make MySQL pick one of them as a deadlock victim (1213) or time
a lock wait out: the statements that claim, release or recover a row, and the
transaction that closes it, are tried again up to 3 times (nothing was written then),
so a run never stops on a deadlock and a row is never sent again because recording
the answer deadlocked. Stuck rows are taken back one by one by primary key; if that
still deadlocks, the next run takes them back.
Stock is never pushed for an upload: PrestaShop lowers it when it creates the order.

### Fiscal journal lines (type `journal`, module 0.9.0)

Every line of the fiscal journal (`backups/fiscal-journal/`, see `docs/verifactu.md`)
is also sent to the shop (`POST /module/tpvconnect/journal`, signed like the other
endpoints), so a number is never repeated even if the server journal is lost.

- Queued by the journal job of `tpv:cron` (`tpv:fiscal:journal`,
  `FiscalJournalShopSync`), right after it brings the journal up to date: one row per
  line without one, `order_id` NULL, `sequence` = the line's `seq`, `request_id`
  `journal-<16 hex of the journal id>-<seq>-<random>`. The payload carries the line
  exactly as the journal file holds it (plus `journal_id`, `seq`, `number`,
  `invoice_type`, `hash`, `line_hash`), so sending never reads the journal and the
  module hashes the same canonical JSON (`CanonicalJson`, the shared vectors in
  `modules/tpvconnect/tests/fixtures/`). Up to 500 rows per run. Queueing starts
  after the last line queued, or after the shop's `contiguous_seq` when that is
  higher (from this minute's `head`, or from `shop-head.json` when it is at most 10
  minutes old): after a restore of the TPV database the lines the shop already
  holds are not sent again.
- Sent in `seq` order: a `journal` row is not claimed while a `journal` row with a
  lower `sequence` is `pending` or `processing` (one in backoff holds the later ones
  back; an `incident` does not).
- The same job asks the module for its `head` once a minute and stores it in
  `shop-head.json` of the journal folders; the guard reads it (see
  `docs/verifactu.md`). Lines after the shop's `contiguous_seq` whose row was lost (a
  restore of the TPV database), or that the shop lost after acknowledging them (a
  restore of the shop: sent before the question but beyond the shop's `last_seq`, or
  all of them when the line right after `contiguous_seq` is one), are queued again,
  the oldest first, up to 500 per run; the next runs go on until every one is back.
  A line in `incident` keeps the shop's `contiguous_seq` at its gap for good: it is
  never queued again by itself (no loop, the outbox does not grow), it stays on the
  incidents screen, and the lines after it go on. The module stores a line once.

| Module answer | Outcome |
|---|---|
| 201 stored, 200 `duplicate: true` | row `done` |
| 404, or a body that is not JSON (module older than 0.9.0) | row back to `pending`, next attempt in 60 minutes, `last_error` «Copia en la tienda no disponible: actualiza el módulo TPV Connect a la versión 0.9.0.»; never an incident, one request an hour. When the module answers the next `head`, the waiting rows are due at once |
| 409 (another line at that position, or the document at another position) | `incident`, never retried by itself and never overwritten; later lines go on |
| 400 (`line_hash` mismatch), 413, 422 | `incident` with the module's details |
| 401 (the shop does not accept the signature: the shared secret differs) | `pending` with the usual backoff; after 6 attempts (the ladder used up) `incident`: «La tienda rechaza la firma de la copia del diario fiscal (HTTP 401) tras 6 intentos: revisa que la clave compartida del TPV y la del módulo TPV Connect coincidan y reintenta esta línea.» The lines behind it are tried in turn; once the secret is fixed, retry the incidents |
| network error, timeout, 429, 5xx | `pending`, the usual backoff |

Journal rows waiting for the module upgrade (the 404 case) are not counted as
pending uploads by the POS sync indicator: they wait for the administrator, and
Ajustes says so.

A line whose number the module cannot store (only letters, digits and `. _ / -`, up
to 60: a coupon sale numbered by a shop with customised order references) becomes an
`incident` before anything is sent: «El número "…" no cabe en la copia de la tienda
(solo letras, cifras y . _ / -, hasta 60): el documento queda solo en el diario del
servidor.» The document is safe in the server journal; later lines go on.

A `pending` row behind a `discarded` one (an earlier row of its sale, or the row in
its `depends_on`) can never upload. Each run moves it to `incident` with
`last_error` "Depende de una operación descartada", so the administrator sees it and
can discard it too, instead of it waiting forever.

### Manual sync and the POS timer

`POST /api/sync/now` uploads the due rows and then refreshes the stock (never the
full catalog, which is the nightly `tpv:catalog:sync --full`). The POS calls it
every minute without a body flag: only rows whose `next_attempt_at` has come are
sent, so the growing wait above applies while a POS is open. The «Sincronizar
ahora» buttons (header and Ajustes) send `{"manual": true}`, which first makes every
`pending` row due (`OutboxSync::makePendingDue`) and so retries them all now.

The timer call skips the stock read when the stock was read less than
`SyncStatusController::TIMER_STOCK_FRESH_SECONDS` (90 s) ago, and answers
`counts: null, stock_fresh: true`. The cron's minute job keeps the stock fresh, and
every read is one PrestaShop request per page (`stock_availables`, pages of 1000
rows), each one booting the shop: every open till reading it again every minute
slowed the shop's back office down. When the cron stops, the stock grows older than
90 s and the timer reads it again. The buttons always read it.

The manual call also imports the products PrestaShop has and `catalog_product`
lacks (`CatalogSyncService::importMissingProducts`), before the stock refresh: it
reads only `products?display=[id,reference]` (pages of 1000) to find them, leaves
the generic free-item products out, and writes the new products with their
combinations, attributes, stock, missing categories and authoritative prices with
`INSERT IGNORE` only, never rewriting an existing row. It is not gated on the
nightly sync (it runs even if that already ran today). The full sync, the stock
sync and this import write only while holding one MySQL named lock
(`CatalogWriteLock`, per database; row locks cannot order them on an empty
catalog), always taken after their PrestaShop reads: the full sync waits up to
120 s for it, the stock sync 10 s, a click 3 s. A click that cannot get it imports
nothing and answers `new_products_busy: true` («Se está cargando el catálogo:
vuelve a pulsar en unos minutos»); that click also skips the stock refresh
(`stock_skipped_reason: "catalog_busy"`, not an error).

The whole click has one deadline, counted from the start of the request so it ends
within the hosting's 35 s: the import starts no PrestaShop request after 18 s
(including the per-product price requests: a product whose prices do not all fit
is not imported in that click and stays remaining), then waits at most 3 s for the
lock and writes; the stock refresh only starts before 15 s and waits at most 3 s
for the lock (`stock_skipped_reason: "click_deadline"` otherwise; the cron's minute
job refreshes it). One call imports at most 50 products and 150 price requests; a
product with more than 149 combinations never fits a click and is left to the
nightly full load (`deferred`). An id the light read lists but the full read does
not return is skipped and not counted as remaining; the next missing ids take its
place. The response carries `new_products: {imported, remaining, deferred}` or a
fixed Spanish `new_products_error` with `new_products_error_code` (`catalog_busy`,
`import_failed`, `click_deadline`; the cause of a failure is logged on the server,
never returned), while the upload and the stock refresh still happen. The till
says «N productos nuevos traídos de PrestaShop», «Quedan N: vuelve a pulsar
Sincronizar» when more remain and «N productos con muchas tallas o colores
llegarán con la carga de la noche», also when the stock refresh failed. The timer
call never imports anything.

### Stock of operations not uploaded yet

The local `catalog_stock` already counts every sale, refund and restock; PrestaShop
counts them only once their row is uploaded. For each product and combination,
`PendingUploadStock` adds the quantities of the `sale` rows still pending,
processing or in incident and subtracts the restocked lines of the `refund` and
`restock` rows in those statuses (`done` and `discarded` rows never count: one has
moved PrestaShop's stock already, the other never will):

- the absolute stock push (`POST /api/sync/push-stock`, every 30 s from the POS)
  sends `local + owed`, what PrestaShop should show before those uploads apply; the
  upload then moves PrestaShop's stock itself, so nothing is counted twice;
- the stock and catalog sync from PrestaShop store `PrestaShop − owed`, so a sale or
  restock not uploaded yet is not lost from the local copy.

Both read the outbox in the same transaction as `catalog_stock`. Between an upload
reaching PrestaShop and its row becoming `done`, one push or pull can be off by that
quantity; the next one (30 s / 1 min) corrects it.

### Descuentos manuales

`discount_amount` in the sale payload is every discount typed at the till, per product
and on the ticket, in euros with VAT: the lines' full price minus the ticket total. It
is only sent when there is one. TPV Connect 0.11.0 or later applies it to the order as
a cart rule of its own («Descuento TPV»), so the order's total is what was charged and
its lines keep their full price. Refunds do not change: they send what each line paid.

- Earlier module versions ignore the field: the order is created at full price.
- Sales queued before the TPV update have no `discount_amount` and orders already in
  the shop are not touched: both keep the full price.
- If PrestaShop cannot apply the discount to the cent, the order is created at full
  price and the shop's log (Parámetros avanzados > Registros) says so.

## Pending uploads and incidents (PRD I1-I3)

- `GET /api/sync/outbox-status` (anyone logged in) answers
  `{"data": {"pending": 3, "incidents": 1}}`: `pending` counts `pending` and
  `processing` rows. The header's sync indicator shows both next to the catalog state
  (polled with `/api/sync/status`), and the cash close shows "Hay N operaciones
  pendientes de subir a PrestaShop" and the incidents, without blocking the close.
- The incidents screen (sync panel → "Ver incidencias", administrators only) lists the
  `incident` rows: type, ticket code and credit note number, date, `last_error`,
  attempts and how many rows of the sale wait behind. The data is corrected in
  PrestaShop or in the TPV; the screen only retries:
  - `GET /api/incidents` — the list;
  - `POST /api/incidents/{id}/retry` — that row back to `pending`, `attempts = 0`,
    due now (a conditional UPDATE on `status = 'incident'`);
  - `POST /api/incidents/order/{order_id}/retry` — every incident of one sale; they
    still upload in `sequence` order.

  - `POST /api/incidents/{id}/discard` with an optional `{"reason": "..."}` (up to 255
    characters; anything but text → 400 `invalid_reason`) — gives up uploading a row
    PrestaShop will never accept (a deleted product). A conditional UPDATE on
    `status = 'incident'` makes it `discarded` and stores `discarded_by_user_id` (the
    session's administrator), `discarded_at` and `discard_reason`; `last_error` and
    `attempts` stay. Answers `{"data": {"discarded": [id, ...]}}`, this row first.
    The local sale, its ticket and the cash do not change.
  - `GET /api/incidents/discarded` — the last 20 discarded rows, newest first, with
    who (`discarded_by`, the user's name), when and why; the screen shows them
    read-only under "Descartadas recientes".

  The POSTs take a JSON body only (415 otherwise), answer 401 without a session, 403
  to anyone but an administrator, and 409 `{"code": "not_incident"}` when there is
  nothing left to retry or discard (retried, uploaded or discarded meanwhile). Before
  migration Version00000036 is applied a discard answers 503 `discard_not_ready`.

- **Dependants of a discard.** OutboxSync only claims a `pending` row whose earlier
  rows of the same sale are `done` and whose `depends_on` row is `done`, so a row
  behind a discarded one could never upload. A discard therefore also discards, with
  the same who/when/why, every `pending` or `incident` row that waits behind it: the
  later rows of the same sale (higher `sequence`: its refunds and exchanges), the rows
  whose `depends_on` is it (the sales of a customer created at the till), and in turn
  what waits behind those. Each incident in `GET /api/incidents` carries `dependants`,
  that count, and the confirmation says it: "¿Descartar esta incidencia? La venta
  queda en el TPV (caja y ticket no cambian) pero no se subirá a PrestaShop, y N
  operaciones que dependen de ella."
- Discarded rows are terminal: never claimed (only `pending` is), never retried (the
  retry is conditional on `incident`), and left out of `pending`, `incidents`,
  `blocked`, the incident list and its `waiting_behind`.
- The screen shows a plain Spanish headline for each error (for example "Product not
  found" → "El producto ya no existe en PrestaShop", HTTP 401/403 → "La clave de
  conexión con PrestaShop no tiene permiso", "Failed N times in a row." → "El TPV no
  pudo guardar la respuesta de PrestaShop", otherwise "PrestaShop rechazó la
  operación"), with the raw `last_error` below it.

## Schema (Version00000031LocalFirstOrders)

- `order_meta`: `id` primary key, `reference VARCHAR(9)` unique, `ps_order_id` NULL
  and unique, `ps_reference VARCHAR(9)` NULL; `synced` is the sync flag. Existing
  sales keep their `ps_order_id`, are synced, and take their stored reference as
  `reference` when it is unique and at most 9 characters.
- `movement.order_id` (local sale of a sale movement).
- `outbox`: `type`, `order_id`, `sequence`, `request_id` (unique), `payload`, `status`
  (`pending`, `processing`, `done`, `incident`, `discarded`), `attempts`, `next_attempt_at`,
  `claim_token`, `claimed_at`, `last_error`, timestamps. The old, unused
  `offline_queue` table is left as it was.
- Version00000036OutboxDiscard adds `outbox.discarded_at`, `discarded_by_user_id` and
  `discard_reason` (all NULL; nothing existing is rewritten).
