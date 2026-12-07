<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Http\DependencyInjection;

use Middag\Framework\Http\DependencyInjection\CsrfServices;
use Middag\Framework\Http\Inertia\XsrfCookieListener;
use Middag\Framework\Http\Security\CsrfTokenShareListener;
use Middag\Framework\Http\Security\CsrfTokenVerifierInterface;
use Middag\Framework\Http\Security\SessionCsrfTokenStorage;
use Middag\Framework\Http\Security\SymfonyCsrfTokenVerifier;
use Middag\Framework\Tests\Http\Support\StubCsrfVerifier;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\SessionInterface;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Security\Csrf\TokenStorage\ClearableTokenStorageInterface;

/**
 * The CSRF services of the standalone composition: the storage over the
 * injected session, the factory, the Symfony verifier behind the port, and the
 * two listeners, with the session keys as options.
 *
 * @internal
 */
#[CoversClass(CsrfServices::class)]
final class CsrfServicesTest extends TestCase
{
    #[Test]
    public function itRegistersTheServicesAndTheAliases(): void
    {
        $container = new ContainerBuilder();

        CsrfServices::register($container);

        self::assertSame(SessionCsrfTokenStorage::class, $container->getDefinition(CsrfServices::STORAGE_ID)->getClass());
        self::assertSame(CsrfServices::STORAGE_ID, (string) $container->getAlias(ClearableTokenStorageInterface::class));
        self::assertSame(SymfonyCsrfTokenVerifier::class, $container->getDefinition(CsrfServices::VERIFIER_ID)->getClass());
        self::assertSame(CsrfServices::VERIFIER_ID, (string) $container->getAlias(CsrfTokenVerifierInterface::class));
        self::assertTrue($container->getParameter(CsrfServices::SESSION_BOUND_PARAMETER), 'the gate reads it to know a session is bound');
    }

    #[Test]
    public function theListenersCarryTheTagsOfTheirAttributes(): void
    {
        $container = new ContainerBuilder();

        CsrfServices::register($container);

        $share = $container->getDefinition('middag.listener.csrf_token_share');
        self::assertSame(CsrfTokenShareListener::class, $share->getClass());
        self::assertSame([
            ['event' => KernelEvents::CONTROLLER, 'method' => '__invoke', 'priority' => 118],
            ['event' => KernelEvents::RESPONSE, 'method' => 'refresh', 'priority' => -90],
        ], $share->getTag('kernel.event_listener'));

        $cookie = $container->getDefinition('middag.listener.xsrf_cookie');
        self::assertSame(XsrfCookieListener::class, $cookie->getClass());
        self::assertSame([['event' => KernelEvents::RESPONSE, 'method' => '__invoke', 'priority' => -100]], $cookie->getTag('kernel.event_listener'));
    }

    #[Test]
    public function theStandaloneKeysAreTheDefaults(): void
    {
        $container = new ContainerBuilder();
        CsrfServices::register($container);

        self::assertSame('_csrf', $container->getDefinition(CsrfServices::STORAGE_ID)->getArgument(1));
        self::assertSame(['/', 'lax', null, null, 'XSRF-TOKEN'], $container->getDefinition('middag.listener.xsrf_cookie')->getArguments());
    }

    #[Test]
    public function aHostPassesItsKeysAsParametersWithoutChangingAClass(): void
    {
        $container = new ContainerBuilder();
        $container->setParameter(CsrfServices::NAMESPACE_PARAMETER, 'component_csrf');
        $container->setParameter(CsrfServices::COOKIE_PATH_PARAMETER, '/app');
        $container->setParameter(CsrfServices::COOKIE_SAMESITE_PARAMETER, 'strict');
        $container->setParameter(CsrfServices::COOKIE_DOMAIN_PARAMETER, 'example.test');
        $container->setParameter(CsrfServices::COOKIE_SECURE_PARAMETER, true);
        $container->setParameter(CsrfServices::XSRF_COOKIE_NAME_PARAMETER, 'COMPONENT-XSRF-TOKEN');
        $container->register(SessionInterface::class, Session::class)->setSynthetic(true)->setPublic(true);

        CsrfServices::register($container);
        $container->getDefinition(CsrfServices::STORAGE_ID)->setPublic(true);
        $container->getDefinition('middag.listener.xsrf_cookie')->setPublic(true);
        $container->compile();

        $session = new Session(new MockArraySessionStorage());
        $container->set(SessionInterface::class, $session);

        $storage = $container->get(CsrfServices::STORAGE_ID);
        self::assertInstanceOf(SessionCsrfTokenStorage::class, $storage);
        $storage->setToken('middag', 'v');
        self::assertSame('v', $session->get('component_csrf/middag'));
        self::assertInstanceOf(XsrfCookieListener::class, $container->get('middag.listener.xsrf_cookie'));
        self::assertSame(['/app', 'strict', 'example.test', true, 'COMPONENT-XSRF-TOKEN'], $container->getDefinition('middag.listener.xsrf_cookie')->getArguments());
    }

    #[Test]
    public function aVerifierTheCompositionBoundFirstWins(): void
    {
        $container = new ContainerBuilder();
        $container->register(CsrfTokenVerifierInterface::class, StubCsrfVerifier::class);

        CsrfServices::register($container);

        self::assertSame(StubCsrfVerifier::class, $container->getDefinition(CsrfTokenVerifierInterface::class)->getClass());
        self::assertFalse($container->hasDefinition(CsrfServices::VERIFIER_ID));
    }
}
