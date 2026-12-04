<?php

declare(strict_types=1);

namespace VenPosTPV\Controller\Api;

use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;
use VenPosTPV\Service\Catalog\CatalogSyncService;
use VenPosTPV\Service\Catalog\Exception\CatalogWriteBusyException;
use VenPosTPV\Service\Sync\OutboxSync;
use VenPosTPV\Service\Sync\StockPushService;
use VenPosTPV\Service\Sync\SyncStatusService;

#[AsController]
class SyncStatusController
{
    /*
     * A manual click must end within the hosting's 35 s, counted from the start of
     * the request: one deadline for the whole click. The import starts no
     * PrestaShop read after IMPORT_DEADLINE_SECONDS, then may wait
     * CatalogSyncService::IMPORT_LOCK_WAIT_SECONDS for the catalog lock and write
     * (a few seconds). The stock refresh (reading every stock row) only starts
     * before STOCK_REFRESH_DEADLINE_SECONDS and waits for the lock at most
     * CLICK_STOCK_LOCK_WAIT_SECONDS; otherwise the cron's minute job refreshes it.
     */
    public const IMPORT_DEADLINE_SECONDS = 18;
    public const STOCK_REFRESH_DEADLINE_SECONDS = 15;
    public const CLICK_STOCK_LOCK_WAIT_SECONDS = 3;

    /**
     * The POS timer (every open till, every minute) skips the stock read when the
     * stock was read less than this ago: the cron's minute job keeps it fresh, and
     * each read is dozens of PrestaShop requests that slow the shop down. When the
     * cron stops, the stock grows older than this and the timer reads it again.
     */
    public const TIMER_STOCK_FRESH_SECONDS = 90;

    /** What the till says when the catalog is being written by another sync. */
    public const CATALOG_BUSY_MESSAGE = 'Se está cargando el catálogo: vuelve a pulsar en unos minutos';

    /** What the till says when the import failed; the cause stays in the server log. */
    public const IMPORT_FAILED_MESSAGE = 'No se pudieron traer los productos nuevos de PrestaShop';

    /** What the till says when the click had no time left to import. */
    public const NO_TIME_MESSAGE = 'No ha dado tiempo a traer los productos nuevos: vuelve a pulsar Sincronizar';

    public function __construct(
        private readonly SyncStatusService $syncStatusService,
        private readonly CatalogSyncService $catalogSyncService,
        private readonly StockPushService $stockPushService,
        private readonly ?OutboxSync $outboxSync = null,
        private readonly LoggerInterface $logger = new NullLogger(),
    ) {
    }

    #[Route('/sync/status', methods: ['GET'])]
    public function index(Request $request): JsonResponse
    {
        // Pentest 2026-12-04 #2: the sync telemetry is for the till's users only.
        if ($request->getSession()->get('user_id') === null) {
            return new JsonResponse(['error' => 'Unauthorized'], Response::HTTP_UNAUTHORIZED);
        }
        $status = $this->syncStatusService->getStatus();

        return new JsonResponse([
            'state' => $status->state,
            'ps_online' => $status->psOnline,
            'latency_ms' => $status->latencyMs,
            'last_syncs' => $status->lastSyncs,
            'freshness' => $status->freshness,
            'pending_ops' => $status->pendingOps,
            'queued_messages' => $status->queuedMessages,
        ]);
    }

    #[Route('/sync/stock', methods: ['POST'])]
    public function syncStock(Request $request): JsonResponse
    {
        $session = $request->getSession();
        if ($session->get('user_id') === null) {
            return new JsonResponse(['error' => 'Unauthorized'], Response::HTTP_UNAUTHORIZED);
        }

        $counts = $this->catalogSyncService->syncStock();

        return new JsonResponse(['data' => ['queued' => true, 'counts' => $counts]], Response::HTTP_OK);
    }

    #[Route('/sync/now', methods: ['POST'])]
    public function syncNow(Request $request): JsonResponse
    {
        $session = $request->getSession();
        if ($session->get('user_id') === null) {
            return new JsonResponse(['error' => 'Unauthorized'], Response::HTTP_UNAUTHORIZED);
        }

        $startedAt = $this->now();

        // Nothing below reads the session: free its lock now, so the till's other
        // requests do not wait for PrestaShop.
        $session->save();

        // Pending sales and refunds go first: they matter more than the catalog.
        // Only the header button ({"manual": true}) retries every pending row now; the
        // POS timer calls this endpoint every minute and must keep the growing wait
        // between retries (PRD S4), so it uploads only the rows already due.
        $manual = $this->isManual($request);
        $outbox = null;
        if ($this->outboxSync !== null) {
            if ($manual) {
                $this->outboxSync->makePendingDue();
            }
            $outbox = $this->outboxSync->run(50);
        }

        // Only the button brings the products created in PrestaShop since the last
        // full sync: a bounded batch per click, insert-only, whatever the nightly
        // sync did or is doing. Never the timer (it calls this every minute from
        // every open POS). First, so the stock refresh below covers them too.
        $newProducts = null;
        $newProductsError = null;
        $newProductsErrorCode = null;
        $newProductsBusy = false;
        if ($manual) {
            $importDeadline = $startedAt + self::IMPORT_DEADLINE_SECONDS;
            if ($this->now() >= $importDeadline) {
                $newProductsError = self::NO_TIME_MESSAGE;
                $newProductsErrorCode = 'click_deadline';
            } else {
                try {
                    $newProducts = $this->catalogSyncService->importMissingProducts($importDeadline);
                } catch (CatalogWriteBusyException) {
                    $newProductsError = self::CATALOG_BUSY_MESSAGE;
                    $newProductsErrorCode = 'catalog_busy';
                    $newProductsBusy = true;
                } catch (\Throwable $e) {
                    $this->logger->error('Importing the new products from PrestaShop failed', ['exception' => $e]);
                    $newProductsError = self::IMPORT_FAILED_MESSAGE;
                    $newProductsErrorCode = 'import_failed';
                }
            }
        }

        // In a click, the stock refresh is skipped when the full sync holds the
        // catalog lock (it would only wait and fail) or the click has no time left.
        $stockSkippedReason = null;
        if ($manual && $newProductsBusy) {
            $stockSkippedReason = 'catalog_busy';
        } elseif ($manual && $this->now() - $startedAt > self::STOCK_REFRESH_DEADLINE_SECONDS) {
            $stockSkippedReason = 'click_deadline';
        }
        $stockSkipped = $stockSkippedReason !== null;

        // Stock only. The full catalog asks PrestaShop for the price of every product
        // and combination, which takes minutes on a real shop: run from the browser
        // every minute it filled every PHP worker and hung the TPV. It is the nightly
        // task (tpv:catalog:sync --full).
        $counts = null;
        $catalogError = null;
        $stockBusy = false;
        $stockFresh = !$manual && $this->catalogSyncService->stockSyncedWithin(self::TIMER_STOCK_FRESH_SECONDS);
        try {
            if ($manual && !$stockSkipped) {
                $counts = $this->catalogSyncService->syncStock(self::CLICK_STOCK_LOCK_WAIT_SECONDS);
            } elseif (!$manual && !$stockFresh) {
                // One timer read at a time across every till: the others skip it.
                $counts = $this->catalogSyncService->syncStockUnlessRunning();
                $stockBusy = $counts === null;
            }
        } catch (\Throwable $e) {
            if ($this->outboxSync === null) {
                throw $e;
            }
            $counts = null;
            $catalogError = $e->getMessage();
        }

        $data = ['queued' => true, 'counts' => $counts, 'stock_fresh' => $stockFresh, 'stock_busy' => $stockBusy];
        if ($this->outboxSync !== null) {
            $data['outbox'] = $outbox;
            $data['catalog_error'] = $catalogError;
        }
        if ($manual) {
            $data['new_products'] = $newProducts;
            $data['new_products_error'] = $newProductsError;
            $data['new_products_error_code'] = $newProductsErrorCode;
            $data['new_products_busy'] = $newProductsBusy;
            $data['stock_skipped'] = $stockSkipped;
            $data['stock_skipped_reason'] = $stockSkippedReason;
        }

        return new JsonResponse(['data' => $data]);
    }

    /** Seconds, for the click's time limit; tests override it. */
    protected function now(): float
    {
        return microtime(true);
    }

    private function isManual(Request $request): bool
    {
        $body = json_decode((string) $request->getContent(), true);

        return \is_array($body) && ($body['manual'] ?? null) === true;
    }

    #[Route('/sync/push-stock', methods: ['POST'])]
    public function pushStock(Request $request): JsonResponse
    {
        $session = $request->getSession();
        if ($session->get('user_id') === null) {
            return new JsonResponse(['error' => 'Unauthorized'], Response::HTTP_UNAUTHORIZED);
        }

        $pushed = $this->stockPushService->pushPending();

        return new JsonResponse(['data' => ['pushed' => $pushed]]);
    }
}
