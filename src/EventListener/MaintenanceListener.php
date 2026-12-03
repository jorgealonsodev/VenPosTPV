<?php

declare(strict_types=1);

namespace VenPosTPV\EventListener;

use Symfony\Component\DependencyInjection\Attribute\AutowireServiceClosure;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Twig\Environment;
use VenPosTPV\Service\Maintenance\MaintenanceMode;
use VenPosTPV\Service\Maintenance\MaintenanceResponse;

/**
 * While maintenance mode is on (tpv:maintenance, Ajustes → Acerca de) only
 * administrators use the TPV: a request whose existing session belongs to an admin
 * passes; every other one gets 503 (JSON under /api/, the maintenance page
 * elsewhere), print agents included. Deny by default: only ALLOWED passes, so
 * whoever must get in (an admin) can still log in. Cashier logins are refused by
 * AuthController and SsoController themselves.
 *
 * A request without a session cookie (the print agent API) never starts a session.
 */
final class MaintenanceListener
{
    /** What stays open: the health check and logging in or out. */
    public const ALLOWED = [
        'VenPosTPV\Controller\Api\HealthController::index',
        'VenPosTPV\Controller\App\LoginController::index',
        'VenPosTPV\Controller\App\SsoController::index',
        'VenPosTPV\Controller\Api\AuthController::login',
        'VenPosTPV\Controller\Api\AuthController::logout',
        'VenPosTPV\Controller\Api\AuthController::employeeLookup',
    ];

    /** @param \Closure(): Environment $twig only built when the maintenance page is shown */
    public function __construct(
        private readonly MaintenanceMode $maintenance,
        #[AutowireServiceClosure(Environment::class)] private readonly \Closure $twig,
    ) {
    }

    // After the router (32), so the controller is known; before the Origin check (9),
    // the device lookup (8) and the fiscal journal guard (7).
    #[AsEventListener(event: KernelEvents::REQUEST, priority: 16)]
    public function onRequest(RequestEvent $event): void
    {
        if (!$event->isMainRequest() || !$this->maintenance->isOn()) {
            return;
        }
        $request = $event->getRequest();
        if (\in_array($request->attributes->get('_controller'), self::ALLOWED, true)) {
            return;
        }
        if ($request->hasPreviousSession() && $request->getSession()->get('role') === 'admin') {
            return;
        }

        if (str_starts_with($request->getPathInfo(), '/api/')) {
            $event->setResponse(MaintenanceResponse::json());

            return;
        }
        $event->setResponse(MaintenanceResponse::html(($this->twig)()->render('maintenance.html.twig', [
            'csp_nonce' => (string) $request->attributes->get(SecurityHeadersListener::NONCE_ATTRIBUTE, ''),
            'message' => MaintenanceResponse::MESSAGE,
        ])));
    }
}
