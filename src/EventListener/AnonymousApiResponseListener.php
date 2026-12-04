<?php

declare(strict_types=1);

namespace VenPosTPV\EventListener;

use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Pentest 2026-12-04 #3: an anonymous caller could map the API by its answers, an
 * administrators-only route (403) apart from one that needs a session (401), and
 * each route's methods from a 405 and its Allow header. For callers without a
 * signed-in session, a 403 under /api becomes the 401 every session route gives and
 * a wrong method becomes the 404 of a missing route. Signed-in users keep the
 * messages, and the login keeps its 403 for a locked account.
 */
final class AnonymousApiResponseListener
{
    #[AsEventListener(event: KernelEvents::EXCEPTION, priority: 64)]
    public function onException(ExceptionEvent $event): void
    {
        $request = $event->getRequest();
        if ($event->getThrowable() instanceof MethodNotAllowedHttpException && self::isApi($request) && self::isAnonymous($request)) {
            $event->setThrowable(new NotFoundHttpException('Not Found'));
        }
    }

    #[AsEventListener(event: KernelEvents::RESPONSE, priority: -128)]
    public function onResponse(ResponseEvent $event): void
    {
        $request = $event->getRequest();
        if (!$event->isMainRequest() || $event->getResponse()->getStatusCode() !== Response::HTTP_FORBIDDEN) {
            return;
        }
        if (!self::isApi($request) || str_starts_with($request->getPathInfo(), '/api/auth/') || !self::isAnonymous($request)) {
            return;
        }
        $response = new JsonResponse(['error' => 'Unauthorized'], Response::HTTP_UNAUTHORIZED);
        $response->headers->set('Cache-Control', 'no-store, private');
        $event->setResponse($response);
    }

    private static function isApi(Request $request): bool
    {
        return str_starts_with($request->getPathInfo(), '/api/');
    }

    /** Without a session cookie the session is never started, so no cookie is issued. */
    private static function isAnonymous(Request $request): bool
    {
        if (!$request->hasSession() || !$request->hasPreviousSession()) {
            return true;
        }

        return $request->getSession()->get('user_id') === null;
    }
}
