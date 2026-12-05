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
use Middag\Framework\Http\Contract\AuthenticatorInterface;
use Middag\Framework\Http\EventListener\RouteAccessListener;
use Middag\Framework\Http\Security\AbstractCsrfTokenVerifier;
use Middag\Framework\Http\Security\AccessDefault;
use Middag\Framework\Http\Security\AccessGate;
use Middag\Framework\Http\Security\AccessOutcome;
use Middag\Framework\Http\Security\AccessRequirementReader;
use Middag\Framework\Http\Session\HostSessionStorage;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Controller\ArgumentResolver;
use Symfony\Component\HttpKernel\Controller\ControllerResolver;
use Symfony\Component\HttpKernel\Controller\ValueResolverInterface;
use Symfony\Component\HttpKernel\ControllerMetadata\ArgumentMetadata;
use Symfony\Component\HttpKernel\Event\ControllerEvent;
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
 * It drives the kernel {@see self::createKernel()} returns. The default is a
 * real Symfony `HttpKernel` with the framework's own {@see RouteAccessListener}
 * on `kernel.controller` at priority 128, which calls
 * {@see AccessGate::decide()}, the same function every target calls. A host
 * adapter overrides the hook to run the kit against the kernel it composes
 * itself. A stand-in for the route middleware sits at priority 64, and an
 * instrumented value resolver and the action log when they run: a refused
 * request leaves the log empty.
 *
 * A host whose verifier extends {@see AbstractCsrfTokenVerifier} and checks
 * stateless requests returns it from {@see self::hostCsrfVerifier()}; the kit
 * then proves that a POST without a token is refused both with the host session
 * open and with it closed, whatever the stateless hook does with a request that
 * carries no credential of its own.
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

    #[Test]
    final public function aPostWithoutATokenIsRefusedWhileTheHostSessionIsOpenEvenWithAStatelessHook(): void
    {
        $verifier = $this->statelessVerifierOrSkip();
        $verifier->useHostSession($this->hostSessionStorage(true));
        $this->actAsUser(1, ['known.capability']);

        $request = $this->request('POST');
        $this->assertFalse($request->hasSession(), 'the request carries no framework session of its own');

        $this->assertSame(AccessOutcome::CsrfRejected, $this->statelessGate($verifier)->decide(
            $this->declared($this->requirement('known.capability')),
            $request,
        ));
    }

    #[Test]
    final public function aPostWithoutATokenIsRefusedWhenTheHostSessionIsClosedAndTheHookDoesNotAccept(): void
    {
        $verifier = $this->statelessVerifierOrSkip();
        $verifier->useHostSession($this->hostSessionStorage(false));
        $this->actAsUser(1, ['known.capability']);

        $this->assertSame(AccessOutcome::CsrfRejected, $this->statelessGate($verifier)->decide(
            $this->declared($this->requirement('known.capability')),
            $this->request('POST'),
        ));
    }

    /**
     * The host's CSRF verifier when it extends {@see AbstractCsrfTokenVerifier}
     * and implements the stateless hook; `null` skips the stateless cases.
     * Return a new instance on each call.
     */
    protected function hostCsrfVerifier(): ?AbstractCsrfTokenVerifier
    {
        return null;
    }

    /**
     * The kernel the order clauses drive. The default composes a Symfony
     * `HttpKernel` with {@see RouteAccessListener} over `$gate` at priority 128
     * on `kernel.controller`.
     *
     * A host adapter overrides it to return the kernel it composes itself.
     * That kernel must decide access with the ports this fixture returns, so
     * {@see self::actAsAnonymous()} and {@see self::actAsUser()} reach it; it
     * must register `$middleware` on `kernel.controller` at priority 64, where
     * route middleware runs, and offer `$resolver` among its argument value
     * resolvers. The request arrives with `_controller` already set to the
     * kit's action and asks for JSON; the kernel is handled with
     * `$catch = false`, so a refusal reaches the kit as the thrown exception.
     *
     * @param AccessGate                      $gate          the gate built from this fixture's ports
     * @param AuthenticatorInterface          $authenticator the authenticator of `$gate`
     * @param callable(ControllerEvent): void $middleware    the stand-in for the route middleware
     * @param ValueResolverInterface          $resolver      the instrumented resolver of the action's argument
     */
    protected function createKernel(
        AccessGate $gate,
        AuthenticatorInterface $authenticator,
        callable $middleware,
        ValueResolverInterface $resolver,
    ): HttpKernelInterface {
        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(KernelEvents::CONTROLLER, new RouteAccessListener($gate, new AccessRequirementReader(), $authenticator), 128);
        $dispatcher->addListener(KernelEvents::CONTROLLER, $middleware, 64);

        return new HttpKernel($dispatcher, new ControllerResolver(), null, new ArgumentResolver(null, [$resolver]));
    }

    private function statelessVerifierOrSkip(): AbstractCsrfTokenVerifier
    {
        $verifier = $this->hostCsrfVerifier();

        if (!$verifier instanceof AbstractCsrfTokenVerifier) {
            $this->markTestSkipped('The host verifier does not implement the stateless hook.');
        }

        return $verifier;
    }

    private function statelessGate(AbstractCsrfTokenVerifier $verifier): AccessGate
    {
        return new AccessGate($this->authenticator(), $this->capabilityChecker(), AccessDefault::RequireLogin, null, $verifier, true);
    }

    private function hostSessionStorage(bool $active): HostSessionStorage
    {
        $storage = self::createStub(HostSessionStorage::class);
        $storage->method('hostSessionActive')->willReturn($active);

        return $storage;
    }

    /**
     * Drives the kernel of {@see self::createKernel()} over an action that declares `#[Auth(capabilities: ['known.capability'])]`.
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
        $middleware = static function () use ($log): void {
            $log->append('middleware');
        };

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

        $kernel = $this->createKernel($gate, $authenticator, $middleware, $resolver);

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
