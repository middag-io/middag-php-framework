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

use Closure;
use Middag\Framework\Http\Security\CsrfTokenVerifierFactory;
use Middag\Framework\Tests\Http\Support\CsrfHarness;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Csrf\CsrfTokenManager;
use Symfony\Component\Security\Csrf\TokenGenerator\UriSafeTokenGenerator;

/**
 * The manager is never built with the constructor defaults: the generator, the
 * storage and the namespace are all passed.
 *
 * @internal
 */
#[CoversClass(CsrfTokenVerifierFactory::class)]
final class CsrfTokenVerifierFactoryTest extends TestCase
{
    protected function tearDown(): void
    {
        Request::setTrustedProxies([], Request::HEADER_X_FORWARDED_FOR);
    }

    #[Test]
    public function theManagerIsBuiltWithAllThreeArguments(): void
    {
        $harness = new CsrfHarness();
        $manager = $harness->factory->manager($harness->request());

        self::assertInstanceOf(CsrfTokenManager::class, $manager);
        self::assertInstanceOf(UriSafeTokenGenerator::class, $this->property($manager, 'generator'));
        self::assertSame($harness->storage, $this->property($manager, 'storage'), 'the injected storage, not NativeSessionTokenStorage');
        self::assertInstanceOf(Closure::class, $this->property($manager, 'namespace'), 'a callable over the request, not $_SERVER');
    }

    #[Test]
    public function theStoredTokenHas256BitsOfEntropy(): void
    {
        $harness = new CsrfHarness();
        $harness->factory->manager($harness->request())->getToken('middag');

        // 32 random bytes, URI-safe base64 without padding: 43 characters.
        self::assertSame(43, strlen($harness->storage->getToken('https-middag')));
    }

    #[Test]
    public function theNamespaceFollowsIsSecure(): void
    {
        $harness = new CsrfHarness();

        $harness->factory->manager($harness->request('GET', 'http://app.example.test/'))->getToken('middag');
        $harness->factory->manager($harness->request('GET', 'https://app.example.test/'))->getToken('middag');

        self::assertTrue($harness->storage->hasToken('middag'));
        self::assertTrue($harness->storage->hasToken('https-middag'));
        self::assertNotSame($harness->storage->getToken('middag'), $harness->storage->getToken('https-middag'));
    }

    #[Test]
    public function theNamespaceFollowsATrustedProxy(): void
    {
        Request::setTrustedProxies(['10.0.0.1'], Request::HEADER_X_FORWARDED_PROTO);
        $harness = new CsrfHarness();
        $request = $harness->request('GET', 'http://app.example.test/', server: ['REMOTE_ADDR' => '10.0.0.1', 'HTTP_X_FORWARDED_PROTO' => 'https']);

        self::assertTrue($request->isSecure());

        $harness->factory->manager($request)->getToken('middag');

        self::assertTrue($harness->storage->hasToken('https-middag'));
        self::assertFalse($harness->storage->hasToken('middag'));

        // The same header from a proxy nobody trusts changes nothing.
        $untrusted = $harness->request('GET', 'http://app.example.test/', server: ['REMOTE_ADDR' => '203.0.113.9', 'HTTP_X_FORWARDED_PROTO' => 'https']);
        self::assertFalse($untrusted->isSecure());
    }

    #[Test]
    public function theSessionOpensThroughTheInjectedSession(): void
    {
        $harness = new CsrfHarness();
        self::assertFalse($harness->session->isStarted());

        $harness->factory->manager($harness->request())->getToken('middag');

        self::assertTrue($harness->session->isStarted(), 'the first token opens the session the composition built');
        self::assertTrue($harness->session->has('_csrf/https-middag'));
    }

    #[Test]
    public function aManagerIsBuiltPerRequestSoTheNamespaceReadsThatRequest(): void
    {
        $harness = new CsrfHarness();
        $factory = new CsrfTokenVerifierFactory($harness->storage);

        self::assertNotSame($factory->manager($harness->request()), $factory->manager($harness->request()));
    }

    private function property(object $object, string $name): mixed
    {
        return (new ReflectionProperty($object, $name))->getValue($object);
    }
}
