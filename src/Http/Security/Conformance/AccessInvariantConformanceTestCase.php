<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Http\Security\Conformance;

use ArrayObject;
use Middag\Framework\Exception\MiddagException;
use Middag\Framework\Http\Attribute\Auth;
use Middag\Framework\Http\EventListener\RouteAccessListener;
use Middag\Framework\Http\Security\AccessGate;
use Middag\Framework\Http\Security\AccessOutcome;
use Middag\Framework\Http\Security\AccessRequirementReader;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Controller\ArgumentResolver;
use Symfony\Component\HttpKernel\Controller\ControllerResolver;
use Symfony\Component\HttpKernel\Controller\ValueResolverInterface;
use Symfony\Component\HttpKernel\ControllerMetadata\ArgumentMetadata;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\HttpKernel;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * The part of the kit about order: no argument resolver, route middleware or
 * action runs before login, capability and CSRF are decided, in that order.
 * The CSRF step needs the host's verifier inside the gate that
 * {@see AccessConformanceFixture::createGate()} builds for a bound
 * authenticator.
 *
 * It drives a real Symfony `HttpKernel` with the framework's own
 * {@see RouteAccessListener} on
 * `kernel.controller` at priority 128, which calls {@see AccessGate::decide()},
 * the same function every target calls. A stand-in for the route middleware
 * sits at priority 64, and an instrumented value resolver and the action log
 * when they run: a refused request leaves the log empty.
 *
 * @api
 */
abstract class AccessInvariantConformanceTestCase extends UnknownCapabilityDeniesConformanceTestCase
{
    #[Test]
    final public function nothingRunsBeforeLoginIsDecided(): void
    {
        $this->actAsAnonymous();

        [$response, $log] = $this->drive();

        $this->assertSame(Response::HTTP_UNAUTHORIZED, $response->getStatusCode());
        $this->assertSame([], $log, 'no middleware, resolver or action runs before login is decided');
    }

    #[Test]
    final public function nothingRunsBeforeTheCapabilityIsDecided(): void
    {
        $this->actAsUser(1, []);

        [$response, $log] = $this->drive();

        $this->assertSame(Response::HTTP_FORBIDDEN, $response->getStatusCode());
        $this->assertSame([], $log, 'no middleware, resolver or action runs before the capability is decided');
    }

    #[Test]
    final public function theGateDecidesFirstThenMiddlewareThenArgumentsThenTheAction(): void
    {
        $this->actAsUser(1, ['known.capability']);

        [$response, $log] = $this->drive();

        $this->assertSame(Response::HTTP_OK, $response->getStatusCode());
        $this->assertSame(['middleware', 'resolver', 'action'], $log);
    }

    #[Test]
    final public function loginIsDecidedBeforeTheCapabilityWhenBothWouldFail(): void
    {
        $this->actAsAnonymous();

        // The checker must not even be asked for an anonymous caller: the
        // outcome is login required, never a capability refusal.
        $outcome = $this->createGate($this->authenticator(), $this->capabilityChecker())->decide(
            $this->declared($this->requirement('unknown.capability')),
            $this->request('GET'),
        );

        $this->assertSame(AccessOutcome::LoginRequired, $outcome);
    }

    #[Test]
    final public function aPostWithoutATokenIsRefusedByTheSameFunctionBeforeAnythingRuns(): void
    {
        $this->actAsUser(1, ['known.capability']);

        $outcome = $this->createGate($this->authenticator(), $this->capabilityChecker())->decide(
            $this->declared($this->requirement('known.capability')),
            $this->request('POST'),
        );

        $this->assertSame(AccessOutcome::CsrfRejected, $outcome);

        [$response, $log, $code] = $this->drive('POST');

        $this->assertSame(Response::HTTP_FORBIDDEN, $response->getStatusCode());
        $this->assertSame('csrf_token_mismatch', $code);
        $this->assertSame([], $log, 'no middleware, resolver or action runs before the CSRF token is decided');
    }

    #[Test]
    final public function csrfIsDecidedAfterLoginAndAfterTheCapability(): void
    {
        $this->actAsAnonymous();
        [$response, $log, $code] = $this->drive('POST');

        $this->assertSame(Response::HTTP_UNAUTHORIZED, $response->getStatusCode(), 'an anonymous POST gets the login answer, not the CSRF answer');
        $this->assertNotSame('csrf_token_mismatch', $code);
        $this->assertSame([], $log);

        $this->actAsUser(1, []);
        [$response, $log, $code] = $this->drive('POST');

        $this->assertSame(Response::HTTP_FORBIDDEN, $response->getStatusCode());
        $this->assertNotSame('csrf_token_mismatch', $code, 'a missing capability is refused before the CSRF token is looked at');
        $this->assertSame([], $log);
    }

    #[Test]
    final public function aSafeRequestNeedsNoToken(): void
    {
        $this->actAsUser(1, ['known.capability']);

        $outcome = $this->createGate($this->authenticator(), $this->capabilityChecker())->decide(
            $this->declared($this->requirement('known.capability')),
            $this->request('GET'),
        );

        $this->assertSame(AccessOutcome::Granted, $outcome);
    }

    /**
     * Drives the real kernel listener, {@see RouteAccessListener} at priority
     * 128, over an action that declares `#[Auth(capabilities: ['known.capability'])]`.
     * The caller asks for JSON, so a refusal is the thrown 401 or 403. The
     * third element is the envelope code the refusal declares, if any.
     *
     * @return array{0: Response, 1: list<string>, 2: null|string}
     */
    private function drive(string $method = 'GET'): array
    {
        $log = new ArrayObject();
        $authenticator = $this->authenticator();
        $gate = $this->createGate($authenticator, $this->capabilityChecker());
        $dispatcher = new EventDispatcher();

        $dispatcher->addListener(KernelEvents::CONTROLLER, new RouteAccessListener($gate, new AccessRequirementReader(), $authenticator), 128);
        $dispatcher->addListener(KernelEvents::CONTROLLER, static function () use ($log): void {
            $log->append('middleware');
        }, 64);

        $resolver = new readonly class($log) implements ValueResolverInterface {
            /** @param ArrayObject<int, string> $log */
            public function __construct(private ArrayObject $log) {}

            public function resolve(Request $request, ArgumentMetadata $argument): iterable
            {
                if ('probe' !== $argument->getName()) {
                    return [];
                }

                $this->log->append('resolver');

                return ['probe'];
            }
        };

        $request = $this->request($method);
        $request->headers->set('Accept', 'application/json');
        $request->attributes->set('_controller', #[Auth(capabilities: ['known.capability'])] static function (string $probe) use ($log): Response {
            $log->append('action');

            return new Response($probe);
        });

        $kernel = new HttpKernel($dispatcher, new ControllerResolver(), null, new ArgumentResolver(null, [$resolver]));

        $code = null;

        try {
            $response = $kernel->handle($request, HttpKernelInterface::MAIN_REQUEST, false);
        } catch (HttpExceptionInterface $httpException) {
            $response = new Response('', $httpException->getStatusCode(), $httpException->getHeaders());
            $code = $httpException instanceof MiddagException ? $httpException->getErrorCode() : null;
        }

        return [$response, $log->getArrayCopy(), $code];
    }
}
