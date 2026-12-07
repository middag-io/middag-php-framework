<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Http\Security;

use LogicException;
use Middag\Framework\Http\Security\AbstractCsrfTokenVerifier;
use Middag\Framework\Http\Security\SymfonyCsrfTokenVerifier;
use Middag\Framework\Tests\Http\Session\Fixture\ArrayHostSessionStorage;
use Middag\Framework\Tests\Http\Support\StatelessProbeVerifier;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use Symfony\Component\HttpFoundation\Request;

/**
 * The stateless hook of the abstract verifier: when it is consulted, and what
 * its answer decides.
 *
 * @internal
 */
#[CoversClass(AbstractCsrfTokenVerifier::class)]
final class CsrfStatelessHookTest extends TestCase
{
    #[Test]
    public function withoutAHostStorageTheHookIsNeverConsulted(): void
    {
        $verifier = new StatelessProbeVerifier(true);

        self::assertFalse($verifier->isRequestValid($this->post(), 'id'));
        self::assertSame(0, $verifier->hookCalls);
        self::assertTrue($verifier->isRequestValid($this->post('good-token'), 'id'));
    }

    #[Test]
    public function withTheHostSessionOpenTheHookIsNeverConsulted(): void
    {
        $verifier = new StatelessProbeVerifier(true);
        $verifier->useHostSession($this->storage(true));

        self::assertFalse($verifier->isRequestValid($this->post(), 'id'));
        self::assertSame(0, $verifier->hookCalls);
    }

    #[Test]
    public function withTheHostSessionClosedAHookThatAcceptsDecides(): void
    {
        $verifier = new StatelessProbeVerifier(true);
        $verifier->useHostSession($this->storage(false));

        self::assertTrue($verifier->isRequestValid($this->post(), 'id'));
        self::assertSame(1, $verifier->hookCalls);
    }

    #[Test]
    public function withTheHostSessionClosedAHookThatRefusesDecidesEvenOverAValidToken(): void
    {
        $verifier = new StatelessProbeVerifier(false);
        $verifier->useHostSession($this->storage(false));

        self::assertFalse($verifier->isRequestValid($this->post('good-token'), 'id'));
        self::assertSame(1, $verifier->hookCalls);
    }

    #[Test]
    public function withTheHostSessionClosedAHookThatReturnsNullFallsBackToTheToken(): void
    {
        $verifier = new StatelessProbeVerifier();
        $verifier->useHostSession($this->storage(false));

        self::assertFalse($verifier->isRequestValid($this->post(), 'id'));
        self::assertTrue($verifier->isRequestValid($this->post('good-token'), 'id'));
        self::assertSame(2, $verifier->hookCalls);
    }

    #[Test]
    public function aSafeRequestIsValidBeforeTheHook(): void
    {
        $verifier = new StatelessProbeVerifier(false);
        $verifier->useHostSession($this->storage(false));

        self::assertTrue($verifier->isRequestValid(Request::create('https://app.example/x', 'GET'), 'id'));
        self::assertSame(0, $verifier->hookCalls);
    }

    #[Test]
    public function withoutAHostCookieSessionACrossOriginRequestTheHookAcceptsIsAccepted(): void
    {
        $verifier = new StatelessProbeVerifier(true);
        $verifier->useHostSession($this->storage(false));

        self::assertTrue($verifier->isRequestValid($this->crossOrigin(), 'id'));
        self::assertSame(1, $verifier->hookCalls);
    }

    #[Test]
    public function aCrossOriginRequestTheHookDoesNotClaimIsRefusedByTheOriginCheck(): void
    {
        $verifier = new StatelessProbeVerifier();
        $verifier->useHostSession($this->storage(false));

        self::assertFalse($verifier->isRequestValid($this->crossOrigin('good-token'), 'id'));
        self::assertSame(1, $verifier->hookCalls);
    }

    #[Test]
    public function withAHostCookieSessionACrossOriginRequestIsRefusedAndTheHookIsNeverConsulted(): void
    {
        $verifier = new StatelessProbeVerifier(true);
        $verifier->useHostSession($this->storage(true));

        self::assertFalse($verifier->isRequestValid($this->crossOrigin('good-token'), 'id'));
        self::assertSame(0, $verifier->hookCalls);
    }

    #[Test]
    public function theHostStorageIsSetOnlyOnce(): void
    {
        $verifier = new StatelessProbeVerifier(true);
        $verifier->useHostSession(null);

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('already set');

        $verifier->useHostSession($this->storage(false));
    }

    #[Test]
    public function setterIsFinalHookIsProtectedAndDefaultsToNull(): void
    {
        self::assertTrue((new ReflectionMethod(AbstractCsrfTokenVerifier::class, 'useHostSession'))->isFinal());
        self::assertTrue((new ReflectionMethod(AbstractCsrfTokenVerifier::class, 'isRequestValid'))->isFinal());

        $hook = new ReflectionMethod(AbstractCsrfTokenVerifier::class, 'statelessRequestIsValid');
        self::assertTrue($hook->isProtected());
        self::assertFalse($hook->isAbstract());
        self::assertSame(AbstractCsrfTokenVerifier::class, (new ReflectionMethod(SymfonyCsrfTokenVerifier::class, 'statelessRequestIsValid'))->getDeclaringClass()->getName(), 'src does not implement the hook');
        self::assertFalse((new ReflectionMethod(AbstractCsrfTokenVerifier::class, 'cookieSessionAuthenticated'))->isProtected(), 'the gate is private');
    }

    private function post(?string $token = null): Request
    {
        $request = Request::create('https://app.example/x', 'POST');

        if (null !== $token) {
            $request->headers->set(AbstractCsrfTokenVerifier::HEADER, $token);
        }

        return $request;
    }

    private function crossOrigin(?string $token = null): Request
    {
        $request = $this->post($token);
        $request->headers->set('Origin', 'https://evil.example');

        return $request;
    }

    private function storage(bool $active): ArrayHostSessionStorage
    {
        $storage = new ArrayHostSessionStorage();
        $storage->active = $active;

        return $storage;
    }
}
