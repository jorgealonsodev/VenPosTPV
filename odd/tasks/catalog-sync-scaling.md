# Catalog sync that scales (missing products, batched prices, incremental)

Objective: a catalog sync that stays fast and correct with ~8000 products. Branch per task off main (T1: feat/sync-missing-products). Delivery: ask-on-risk. Runner: `.runtime/php-8.5.12/bin/php vendor/bin/phpunit --testsuite Unit`, `node --test tests/Functional/*.test.cjs`; module tests under modules/tpvconnect/tests.

## Specs

- S1 «el boton de sincronizar tiene que traer los productos que no existan». The manual «Sincronizar ahora» (manual=true only, never the per-minute timer) imports products present in PrestaShop and missing locally:
  - insert-only;
  - at most 50 per click and a ~20 s budget, reporting how many remain;
  - free-item generic products excluded.
- S2 «aunque haya uno general, deberia sicronizar lo qeu no existen». The import runs regardless of the full sync (already ran, scheduled or running) and is safe if it overlaps with it.
- S3 «en un futuro igual hay 8000 productos, hacerlos todos de golpe no parece muy realista». Authoritative prices are fetched in batches from a new tpvconnect module endpoint (hundreds per request) instead of one request per product and combination. A full load of ~8000 products takes minutes.
- S4 Incremental catalog sync of new and edited products, by PrestaShop `date_upd`, every few minutes. The whole catalog's prices are refreshed nightly through the batched endpoint, because promotions and catalog rules change prices without `date_upd`. An id comparison removes or deactivates products deleted in PrestaShop.
- Non-goal (decided 2026-12-03): chunked loading with checkpoints, unless measured times call for it.

## Tasks

- T1 (S1, S2): manual sync imports missing products. Route: delegated (writer, context backstop). Commits be3168a, 95e6176 (deadlock fix after verifier: S1 PASS, S2 blocker on empty catalog_stock). Native review approved and acknowledged (lineage review-c45927630b7bb8ac). Follow-up for the review warnings done (one click deadline, deferred big products, fixed error text, unreturned ids). Status: done, pending deploy.
- T2 (S3): module batched-price endpoint + TPV client using it in the full sync. Route: TBD. Status: pending (after T1: same files). Needs a new tpvconnect version installed on the shop.
- T3 (S4): incremental sync, nightly batched price refresh and deletion reconciliation. Route: TBD. Status: pending (after T2).

## Log

- L1 (2026-12-03, user, verbatim): "el boton de sincronizar tiene que traer los productos que no existan"
- L2 (2026-12-03, user, verbatim): "aunque haya uno general, deberia sicronizar lo qeu no existen"
- L3 (2026-12-03, user, verbatim): "en un futuro igual hay 8000 productos, hacerlos todos de golpe no parece muy realista"
- L4 (2026-12-03): order agreed after "que opinas?" → "si": button first, then batched prices, then incremental with a nightly price refresh; chunks not unless needed.
- L5 (2026-12-03, evidence): the first production full load took ~10 min (20:56–21:07). The cost is fetchAuthoritativePrices (src/Service/Catalog/CatalogSyncService.php:251-280), with one sequential request per product and per combination. Past incident 23c4f4d: syncAll inside the per-minute /api/sync/now hung the hosting.
