<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Http\EventListener;

use Middag\Framework\Http\Auth\CapabilityReference;
use Middag\Framework\Http\Auth\CapabilityRequirement;
use Middag\Framework\Http\Contract\AuthenticatorInterface;
use Middag\Framework\Http\Contract\ExceptionRendererInterface;
use Middag\Framework\Http\Request\ExpectsJson;
use Middag\Framework\Http\Security\AccessGate;
use Middag\Framework\Http\Security\AccessOutcome;
use Middag\Framework\Http\Security\AccessRequirements;
use Middag\Framework\Http\Security\AccessSource;
use Middag\Framework\Kernel\Bootstrap\MaintenanceStop;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ControllerEvent;
use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;
use Throwable;

/**
 * Answers 503 in the place of every route while the application is under
 * maintenance, after the access gate and before the route middleware and the
 * arguments of the action. Who goes on is who is authenticated and holds the
 * capability the application named; the login path of the authenticator stays
 * open, so that this person can sign in. The standalone composition registers
 * it only when the application gives a gate.
 *
 * @internal
 */
final readonly class MaintenanceListener
{
    public function __construct(
        private MaintenanceStop $stop,
        private ExceptionRendererInterface $renderer,
        private ?AuthenticatorInterface $authenticator = null,
        private ?AccessGate $gate = null,
        private ?string $capability = null,
        private ?LoggerInterface $logger = null,
    ) {}

    public function __invoke(ControllerEvent $event): void
    {
        if (!$event->isMainRequest() || !$this->stop->active() || $this->goesOn($event->getRequest())) {
            return;
        }

        $request = $event->getRequest();
        $retryAfter = $this->stop->retryAfter();

        // Rendered here and not thrown, so that a planned stop writes no error.
        $response = $this->renderer->render(
            new ServiceUnavailableHttpException($retryAfter, 'Service Unavailable'),
            $request,
            Response::HTTP_SERVICE_UNAVAILABLE,
            'server_error',
            'Service Unavailable',
            ExpectsJson::check($request),
        );
        $response->headers->set('Retry-After', (string) $retryAfter);

        RefuseController::apply($event, $response);
    }

    private function goesOn(Request $request): bool
    {
        if (!$this->authenticator instanceof AuthenticatorInterface) {
            return false;
        }

        if ($request->getPathInfo() === $this->authenticator->loginPath()) {
            return true;
        }

        if (null === $this->capability || !$this->gate instanceof AccessGate) {
            return false;
        }

        // The one gate decides, as for a route that asks for this capability.
        // The CSRF check already ran for the route itself.
        $requirements = new AccessRequirements(
            login: true,
            requirements: [new CapabilityRequirement(new CapabilityReference($this->capability))],
            source: AccessSource::Declared,
            csrfExempt: true,
            csrfTokenId: 'maintenance',
        );

        try {
            return AccessOutcome::Granted === $this->gate->decide($requirements, $request);
        } catch (Throwable $throwable) {
            $this->logger?->error('The capability that passes a maintenance could not be read; the request is refused.', ['exception' => $throwable]);

            return false;
        }
    }
}
