<?php

declare(strict_types=1);

namespace VenPosTPV\Controller\Api;

use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;
use VenPosTPV\Service\Checkout\FreeItemSettingsStore;
use VenPosTPV\Service\Checkout\FreeItemSetupService;

/**
 * Ajustes → Tienda → «Artículo libre» (docs/prd/articulo-libre.md, A7 and A8), admins
 * only: GET and PUT {enabled, role, max_price, vat_rates}. The answer adds the VAT
 * rates on offer and the chosen ones whose PrestaShop product is still being set up
 * (the «free-item-products» provisioning step does it on its own). The sale screen
 * reads GET /api/checkout/free-item-settings instead.
 */
#[AsController]
final class FreeItemSettingsController
{
    public function __construct(
        private readonly FreeItemSettingsStore $store,
        private readonly FreeItemSetupService $setup,
    ) {
    }

    #[Route('/settings/free-item', methods: ['GET'])]
    public function show(Request $request): JsonResponse
    {
        return $this->denied($request) ?? $this->answer();
    }

    #[Route('/settings/free-item', methods: ['PUT'])]
    public function save(Request $request): JsonResponse
    {
        $denied = $this->denied($request);
        if ($denied !== null) {
            return $denied;
        }
        try {
            $this->store->save(json_decode((string) $request->getContent(), true));
        } catch (\DomainException $e) {
            return new JsonResponse(['error' => $e->getMessage()], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        return $this->answer();
    }

    private function denied(Request $request): ?JsonResponse
    {
        if ($request->getSession()->get('user_id') === null) {
            return new JsonResponse(['error' => 'Unauthorized'], Response::HTTP_UNAUTHORIZED);
        }
        if ($request->getSession()->get('role') !== 'admin') {
            return new JsonResponse(['error' => 'Acceso denegado — solo administradores'], Response::HTTP_FORBIDDEN);
        }

        return null;
    }

    private function answer(): JsonResponse
    {
        return new JsonResponse(['data' => $this->store->load()->toArray() + [
            'available_rates' => FreeItemSettingsStore::OFFERED_RATES,
            'pending_rates' => $this->setup->pendingRates(),
        ]]);
    }
}
