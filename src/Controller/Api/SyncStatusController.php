<?php

declare(strict_types=1);

namespace VenPosTPV\Controller\Api;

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
    /**
     * A manual click that has run this long skips the stock refresh (reading every
     * stock row): the cron refreshes it every minute, and the request must stay
     * within the hosting's 35 s.
     */
    public const STOCK_REFRESH_DEADLINE_SECONDS = 15;

    /** What the till says when the catalog is being written by another sync. */
    public const CATALOG_BUSY_MESSAGE = 'Se está cargando el catálogo: vuelve a pulsar en unos minutos';

    public function __construct(
        private readonly SyncStatusService $syncStatusService,
        private readonly CatalogSyncService $catalogSyncService,
        private readonly StockPushService $stockPushService,
        private readonly ?OutboxSync $outboxSync = null,
    ) {
    }

    #[Route('/sync/status', methods: ['GET'])]
    public function index(): JsonResponse
    {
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
        $newProductsBusy = false;
        if ($manual) {
            try {
                $newProducts = $this->catalogSyncService->importMissingProducts();
            } catch (CatalogWriteBusyException) {
                $newProductsError = self::CATALOG_BUSY_MESSAGE;
                $newProductsBusy = true;
            } catch (\Throwable $e) {
                $newProductsError = $e->getMessage();
            }
        }
        $stockSkipped = $manual && $this->now() - $startedAt > self::STOCK_REFRESH_DEADLINE_SECONDS;

        // Stock only. The full catalog asks PrestaShop for the price of every product
        // and combination, which takes minutes on a real shop: run from the browser
        // every minute it filled every PHP worker and hung the TPV. It is the nightly
        // task (tpv:catalog:sync --full).
        $counts = null;
        $catalogError = null;
        try {
            if (!$stockSkipped) {
                $counts = $this->catalogSyncService->syncStock();
            }
        } catch (\Throwable $e) {
            if ($this->outboxSync === null) {
                throw $e;
            }
            $counts = null;
            $catalogError = $e->getMessage();
        }

        $data = ['queued' => true, 'counts' => $counts];
        if ($this->outboxSync !== null) {
            $data['outbox'] = $outbox;
            $data['catalog_error'] = $catalogError;
        }
        if ($manual) {
            $data['new_products'] = $newProducts;
            $data['new_products_error'] = $newProductsError;
            $data['new_products_busy'] = $newProductsBusy;
            $data['stock_skipped'] = $stockSkipped;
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
