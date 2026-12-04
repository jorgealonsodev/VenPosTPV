<?php

declare(strict_types=1);

namespace VenPosTPV\EventListener;

use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Pentest 2026-12-04 #6: the hosting's filter (ModSecurity) inspects only bodies
 * declared as JSON, so a payload sent as text/plain passed it while the API read it
 * as JSON anyway. Every body the API takes is JSON (the POS, the print agent), so a
 * body under /api that does not say so is refused with 415, before routing: a missing
 * route answers the same, and what the filter did not inspect never reaches the code.
 */
final class ApiJsonBodyListener
{
    private const BODY_METHODS = ['POST', 'PUT', 'PATCH', 'DELETE'];

    /** After the session listener, before routing (32). */
    #[AsEventListener(event: KernelEvents::REQUEST, priority: 48)]
    public function onRequest(RequestEvent $event): void
    {
        $request = $event->getRequest();
        if (!$event->isMainRequest()
            || !str_starts_with($request->getPathInfo(), '/api/')
            || !\in_array($request->getMethod(), self::BODY_METHODS, true)
            || $request->getContent() === ''
            || $request->getContentTypeFormat() === 'json') {
            return;
        }

        $response = new JsonResponse(['error' => 'Se espera un cuerpo JSON'], Response::HTTP_UNSUPPORTED_MEDIA_TYPE);
        $response->headers->set('Cache-Control', 'no-store, private');
        $event->setResponse($response);
    }
}
