<?php

declare(strict_types=1);

namespace VenPosTPV\Controller\Api;

use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;
use VenPosTPV\Service\Maintenance\MaintenanceMode;

/**
 * Ajustes → Acerca de → «Modo mantenimiento». GET (anyone signed in; in practice
 * only admins get through while it is on) {data: {enabled, since}}; PUT {enabled}
 * admins only. Same switch as tpv:maintenance.
 */
#[AsController]
final class MaintenanceController
{
    public function __construct(private readonly MaintenanceMode $maintenance)
    {
    }

    #[Route('/settings/maintenance', methods: ['GET'])]
    public function show(Request $request): JsonResponse
    {
        if ($request->getSession()->get('user_id') === null) {
            return new JsonResponse(['error' => 'Unauthorized'], Response::HTTP_UNAUTHORIZED);
        }

        return $this->answer();
    }

    #[Route('/settings/maintenance', methods: ['PUT'])]
    public function save(Request $request): JsonResponse
    {
        $session = $request->getSession();
        if ($session->get('user_id') === null) {
            return new JsonResponse(['error' => 'Unauthorized'], Response::HTTP_UNAUTHORIZED);
        }
        if ($session->get('role') !== 'admin') {
            return new JsonResponse(['error' => 'Acceso denegado — solo administradores'], Response::HTTP_FORBIDDEN);
        }
        $body = json_decode((string) $request->getContent(), true);
        $enabled = \is_array($body) ? ($body['enabled'] ?? null) : null;
        if (!\is_bool($enabled)) {
            return new JsonResponse(['error' => 'enabled debe ser true o false'], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        try {
            if ($enabled) {
                $by = $session->get('cashier_name');
                $this->maintenance->enable(\is_string($by) && $by !== '' ? $by : null);
            } else {
                $this->maintenance->disable();
            }
        } catch (\RuntimeException) {
            return new JsonResponse(['error' => 'No se pudo cambiar el modo mantenimiento: la carpeta var/ no se puede escribir'], Response::HTTP_INTERNAL_SERVER_ERROR);
        }

        return $this->answer();
    }

    private function answer(): JsonResponse
    {
        $enabled = $this->maintenance->isOn();

        return new JsonResponse(['data' => ['enabled' => $enabled, 'since' => $enabled ? $this->maintenance->since() : null]]);
    }
}
