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
use PHPUnit\Framework\Attributes\DataProvider;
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

    /**
     * @param array<string, string> $headers
     * @param array<string, string> $server
     */
    #[Test]
    #[DataProvider('basicCredentials')]
    public function aCrossOriginRequestWithBasicCredentialsIsRefusedWhateverTheHookSays(array $headers, array $server): void
    {
        $verifier = new StatelessProbeVerifier(true);
        $verifier->useHostSession($this->storage(false));

        $request = $this->crossOrigin();
        $request->headers->add($headers);
        $request->server->add($server);

        if ([] !== $server) {
            $request->headers->remove('Authorization');
        }

        self::assertFalse($verifier->isRequestValid($request, 'id'));
        self::assertSame(0, $verifier->hookCalls);
    }

    /**
     * @param array<string, string> $headers
     * @param array<string, string> $server
     */
    #[Test]
    #[DataProvider('basicCredentials')]
    public function aSameOriginRequestWithBasicCredentialsTheHookAcceptsIsAccepted(array $headers, array $server): void
    {
        $verifier = new StatelessProbeVerifier(true);
        $verifier->useHostSession($this->storage(false));

        $request = $this->post();
        $request->headers->set('Origin', 'https://app.example');
        $request->headers->add($headers);
        $request->server->add($server);

        self::assertTrue($verifier->isRequestValid($request, 'id'));
        self::assertSame(1, $verifier->hookCalls);
    }

    /**
     * @return iterable<string, array{array<string, string>, array<string, string>}>
     */
    public static function basicCredentials(): iterable
    {
        yield 'Basic' => [['Authorization' => 'Basic dXNlcjpwdw=='], []];

        yield 'lower case' => [['Authorization' => 'basic dXNlcjpwdw=='], []];

        yield 'upper case' => [['Authorization' => 'BASIC dXNlcjpwdw=='], []];

        yield 'leading spaces' => [['Authorization' => '   bAsIc dXNlcjpwdw=='], []];

        yield 'PHP_AUTH_USER without the header' => [[], ['PHP_AUTH_USER' => 'user', 'PHP_AUTH_PW' => 'pw']];

        yield 'Digest' => [['Authorization' => 'Digest username="u"'], []];

        yield 'Negotiate' => [['Authorization' => 'Negotiate YIIB'], []];

        yield 'NTLM' => [['Authorization' => 'NTLM TlRMTVNT'], []];

        yield 'REMOTE_USER from the server' => [[], ['REMOTE_USER' => 'sso-user']];

        yield 'AUTH_TYPE from the server' => [[], ['AUTH_TYPE' => 'Negotiate']];

        yield 'PHP_AUTH_DIGEST from the server' => [[], ['PHP_AUTH_DIGEST' => 'username="u"']];

        yield 'REDIRECT_REMOTE_USER after a rewrite' => [[], ['REDIRECT_REMOTE_USER' => 'sso-user']];

        yield 'REDIRECT_AUTH_TYPE after a rewrite' => [[], ['REDIRECT_AUTH_TYPE' => 'Basic']];

        yield 'a verified client certificate' => [[], ['SSL_CLIENT_VERIFY' => 'SUCCESS']];

        yield 'a verified client certificate after a rewrite' => [[], ['REDIRECT_SSL_CLIENT_VERIFY' => 'SUCCESS']];
    }

    #[Test]
    #[DataProvider('globalBags')]
    public function aCrossOriginRequestIsRefusedWhenTheCredentialIsOnlyInAGlobalBag(string $bag, string $name, string $value): void
    {
        $verifier = new StatelessProbeVerifier(true);
        $verifier->useHostSession($this->storage(false));
        $GLOBALS[$bag][$name] = $value;

        try {
            self::assertFalse($verifier->isRequestValid($this->crossOrigin(), 'id'));
            self::assertSame(0, $verifier->hookCalls);
        } finally {
            unset($GLOBALS[$bag][$name]);
        }
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function globalBags(): iterable
    {
        yield 'REMOTE_USER only in $_ENV' => ['_ENV', 'REMOTE_USER', 'sso-user'];

        yield 'REDIRECT_REMOTE_USER only in $_SERVER' => ['_SERVER', 'REDIRECT_REMOTE_USER', 'sso-user'];

        yield 'SSL_CLIENT_VERIFY only in $_ENV' => ['_ENV', 'SSL_CLIENT_VERIFY', 'SUCCESS'];
    }

    #[Test]
    #[DataProvider('unverifiedCertificates')]
    public function aClientCertificateThatWasNotVerifiedIsNoCredential(string $value): void
    {
        $verifier = new StatelessProbeVerifier(true);
        $verifier->useHostSession($this->storage(false));

        $request = $this->crossOrigin();
        $request->server->set('SSL_CLIENT_VERIFY', $value);

        self::assertTrue($verifier->isRequestValid($request, 'id'));
        self::assertSame(1, $verifier->hookCalls);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function unverifiedCertificates(): iterable
    {
        yield 'NONE' => ['NONE'];

        yield 'FAILED' => ['FAILED:certificate has expired'];

        yield 'GENEROUS' => ['GENEROUS'];
    }

    #[Test]
    public function aBearerHeaderIsNotBasic(): void
    {
        $verifier = new StatelessProbeVerifier(true);
        $verifier->useHostSession($this->storage(false));

        $request = $this->crossOrigin();
        $request->headers->set('Authorization', 'Bearer basic-looking-token');

        self::assertTrue($verifier->isRequestValid($request, 'id'));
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
