# Free item parity

Objective: a free item ("artículo libre") works in a sale like any catalog line. Branches: `fix/free-item-refund` (T1), `feat/free-item-settings` (T2), later ones from `main`.
Delivery: one branch per task, T1 deployed first. Runner: PHPUnit with `.runtime/php-8.5.12/bin`, `node` for `tests/Functional/*.test.cjs`, module tests in `modules/tpvconnect/tests`.

## Specs
- S1: «mi clienta, me dice que intento hacer una devolucion y cuando metio el ticket, dice que no seja seleccionar». A free item line can be refunded with its ticket, full or partial, and returned in an exchange; never restocked; the PrestaShop slip goes to its exact order line; the credit note uses its VAT rate. «Venta anterior a las devoluciones: no se puede devolver desde el TPV» stays only for sales that lack the data.
- S2: «hay que tratar un articulo libre como otro cualquiera a la hora de una venta, debe tener la misma fucionalidad». Covers S3-S8.
- S3: a free item can be a new item of an exchange from the screen; two free lines never collide.
- S4: max price, VAT rates, enabled and role of free items can be changed in Ajustes. Removing a rate keeps its generic product ids, so pending sales and refunds of that rate still resolve.
- S5: the «Artículo libre» button recovers from a failed settings load without a page reload.
- S6: an upload refused with «Not a slot…» or «No generic free item product…» triggers the automatic setup and a retry, like «Product not found».
- S7: the «Por producto» report groups concepts that differ only in capitals in one row, sales and refunds alike.
- S8: vouchers and coupons can be used on a ticket with free items, with TPV and PrestaShop totals and VAT matching to the cent. Needs the module redeployed and a trial on a test PrestaShop 9.2 first.
- S9: when the module replays an order that was created but not renamed, its free lines take their concept (ships with the S8 module).
- S10: the credit note of a sale with several VAT rates uses the rate of each returned line, catalog lines included, in the fiscal record and on paper. Credit notes already issued are never changed; sales without per-line VAT keep the average. Credit notes without a TPV sale (without ticket, online) use the catalog rate of each line instead of a fixed 21 %, and paper always shows the recorded VAT.

Out: stock, barcode, labels (no catalog product); 20 lines per rate; category stays «Sin categoría» (docs/prd/informes-ventas.md).

## Tasks
- [x] T1 S1 — delegated; 5e01171, 770e393, merged in 20884ef, deployed 2026-12-24 12:06; refunded by the shop the same day
- [x] T2 S4, S5, S7 — delegated, c341ef5, verified, merged in e40209b, deployed 2026-12-24 12:29
- [x] T3 S3, S6 + review notes of L10 — delegated, d28e88d, verified, merged in e40209b, deployed 2026-12-24 12:29
- [ ] T4 S8, S9 — delegated, da680c2 merged with main in d0f29a1 on feat/free-item-coupons, independent verification in progress
- [x] T5 S10 — delegated, 5304839, verified and natively reviewed, merged in 435d62d, deployed 2026-12-24 12:39

## Log
- L1 (2026-12-24) User: «mi clienta, me dice que intento hacer una devolucion y cuando metio el ticket, dice que no seja seleccionar [Image #1] [Image #2] mira ver que pasa». Order 18842, ticket A26001529, line «KRAKEN L NAVY».
- L2 (2026-12-24) Offered to implement S1 and deploy it to production; user: «si».
- L3 (2026-12-24) User: «hay que tratar un articulo libre como otro cualquiera a la hora de una venta, debe tener la misma fucionalidad, revisa y hay algo mas qeu no funcione con ellos». Read-only audit on 0b607bb found S3-S9.
- L4 (2026-12-24) Asked whether to allow vouchers with free items (module update in the real shop after a PrestaShop 9.2 trial, recommended); user: «haz lo que consideres mas optimo». Taken: do it, as a separate delivery after T1.
- L5 (2026-12-24) T1 written: RED 13/15 on the base, GREEN 15/15; full PHPUnit 2321 tests, only the 3 base failures; 70 JS files and 253 module tests pass. Not tried on a real PrestaShop. Printed credit note VAT (TicketDataResolver) added to the scope of T1, in progress; independent verification pending.
- L6 (2026-12-24) Told the user that catalog-only refunds of mixed-rate sales use the average VAT and should be reviewed apart; user: «haz lo que consideres mas optimo». Taken: S10/T5, after T1.
- L7 (2026-12-24) The 3 failures of the base suite only needed a MySQL container to run `mysqldump` in. With a throwaway mysql:8.0 and `TPV_TEST_MYSQL_CONTAINER` set to its name, the backup, journal reset and journal guard tests pass (8 tests, 134 assertions). Set that variable in every later full run.
- L8 (2026-12-24) Independent verification of 5e01171: S1 behavior PASS against the real module code on a fake shop, 0 differences in 137 lines of catalog, online, no-ticket and exchange refunds. Blocker: `templates/pos.html.twig` kept the old `?v=` of RefundScreen.js, so the till could keep the old screen; fixed. The test cleanup now restores the fiscal chain head. Deploy order: new classes, then OutboxSync, FiscalRecorder, TicketDataResolver, RefundService, rotate `var/cache/prod`, then RefundScreen.js and the template.
- L9 (2026-12-24 12:06) T1 deployed to tpv.clubnatacion.com from main 20884ef: 8 files, server copies matched 0b607bb before, byte comparison matches after, cache rotated to `prod.old-20261224120646`, login 200, new RefundScreen.js served. Hosting and module zips rebuilt. No module change or migration. main not pushed.
- L10 (2026-12-24) Native review of T1 (0b607bb..20884ef, user chose to review; risk, resilience, reliability): approved and acknowledged. Two non-blocking notes go to T3 as tests: recreated generic products with a discounted free line (FreeItemOrderLines), and the container wiring of the OutboxSync order lookup client.
- L11 (2026-12-24) T2 committed as c341ef5 (full suite 2329 tests, 0 failures); independent check with a browser in progress. T3 and T5 start in parallel in their own worktrees.
- L12 (2026-12-24) User: «me dice que si le dejo devolver». First free item refund in production accepted by the TPV; its slip in PrestaShop was not checked.
- L13 (2026-12-24) T3 written (full suite 2332 tests, 0 failures) and merged with T2 on feat/free-item-exchange (71 JS files pass); both are verified and deployed together because T3 needs the T2 setup changes.
- L14 (2026-12-24) T5 written on fix/credit-note-vat (2341 tests, 0 failures). Found: credit notes without a sale were recorded at a fixed 21 % while the paper used the catalog rate. Under the user's «haz lo que consideres mas optimo» (L6), S10 now covers it. Not in scope: the VAT-by-rate report rounds per refund line and leaves out online refunds.
- L15 (2026-12-24) T5 finished: 2349 tests, 0 failures; 70 random no-ticket refunds at 21 % record the same VAT as main; a 10.00 € online refund at 10 % records 0.91 instead of 1.74.
- L16 (2026-12-24 12:29) T2 and T3 deployed from main e40209b: 12 files, server copies matched 20884ef before and match main after, cache rotated to `prod.old-20261224122905`, login and api/health 200, the new endpoint answers 401 without session. Independent verification S3-S7 PASS on d28e88d (2355 PHP tests, 71 JS files, 253 module tests, 0 failures) with a browser at 1366x768 and 1024x768. Added after it: a refused setting scrolls into view (checked in a browser; the first version did not scroll). Native assessment: medium, no review due. No module change or migration.
- L17 (2026-12-24) Production logs read (they are in `/logs/tpv.clubnatacion.com` of the FTPS account; `var/log` stays empty). The refund of A26001529 at 12:12:21 answered 200 and the shop module answered 201 to `/refunds`, so the slip exists. The 12:29 deploy caused one 500 on a status poll (a request running while `var/cache/prod` was rotated). Two `POST /api/refund` 422 at 11:39, before the T1 deploy, from the office connection. PHP-FPM reached `max_children` (10) at 11:50 and 12:11, without failed requests.
- L18 (2026-12-24 12:39) T5 deployed from main 435d62d: CreditNoteVat, TicketDataResolver, FiscalRecorder; server copies matched e40209b before, cache not rotated, login and api/health 200; the unused FreeItemRefundVat.php removed afterwards. Independent verification PASS (19,528 credit notes of 5,948 random sales, 0 deadlocks). Native review approved and acknowledged; its warning (reprints of old no-ticket and online credit notes show the recorded 21 %) is documented in docs/verifactu.md. Follow-ups, not in scope: the VAT report rounds per line and leaves out online refunds; the concurrency test relies on a fixed sleep.
- L19 (2026-12-24) T4 written, module 0.10.0. Trial on a disposable PrestaShop 9.2.2: order total, ticket, sale_line, paid_total and fiscal total always match; the order VAT in PrestaShop differs from the ticket by 0.01-0.02 € on some orders, as catalog lines do (S8 asked VAT to the cent). Suites: 2369 PHP, 266 module, 71 JS files, 0 failures. Rule: whole-ticket coupons count free items; coupons limited to a product, category or brand never reach them. Found, already in catalog tickets: a coupon for one product on a ticket without it is accepted with 0 € and spent.
