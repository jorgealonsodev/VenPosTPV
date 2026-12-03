<?php

declare(strict_types=1);

namespace VenPosTPV\Service\Maintenance;

use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;

/** The answers given while maintenance mode is on (MaintenanceListener, logins). */
final class MaintenanceResponse
{
    public const MESSAGE = 'El TPV está en mantenimiento. Vuelve a intentarlo en unos minutos.';
    public const CODE = 'maintenance';
    public const RETRY_AFTER_SECONDS = 300;

    /** The answer to an API call: 503 {error, code: maintenance}. */
    public static function json(): JsonResponse
    {
        $response = new JsonResponse(['error' => self::MESSAGE, 'code' => self::CODE], Response::HTTP_SERVICE_UNAVAILABLE);
        self::addHeaders($response);

        return $response;
    }

    /** The maintenance page: 503 with the given HTML. */
    public static function html(string $html): Response
    {
        $response = new Response($html, Response::HTTP_SERVICE_UNAVAILABLE, ['Content-Type' => 'text/html; charset=UTF-8']);
        self::addHeaders($response);

        return $response;
    }

    private static function addHeaders(Response $response): void
    {
        $response->headers->set('Retry-After', (string) self::RETRY_AFTER_SECONDS);
        $response->headers->set('Cache-Control', 'no-store');
    }
}
