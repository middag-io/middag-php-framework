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

use InvalidArgumentException;
use Middag\Framework\Http\Security\SessionCsrfTokenStorage;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\Security\Csrf\Exception\TokenNotFoundException;

/**
 * The token storage works over the injected session, with no request stack, in
 * the layout of Symfony's `SessionTokenStorage`, and `clear()` touches only its
 * own namespace.
 *
 * @internal
 */
#[CoversClass(SessionCsrfTokenStorage::class)]
final class SessionCsrfTokenStorageTest extends TestCase
{
    #[Test]
    public function itWorksOverTheInjectedSessionWithoutARequestStack(): void
    {
        $session = new Session(new MockArraySessionStorage());
        $storage = new SessionCsrfTokenStorage($session);

        self::assertFalse($storage->hasToken('middag'));

        $storage->setToken('middag', 'stored-value');

        self::assertTrue($storage->hasToken('middag'));
        self::assertSame('stored-value', $storage->getToken('middag'));
        self::assertSame('stored-value', $session->get('_csrf/middag'), 'the layout of Symfony SessionTokenStorage');
        self::assertSame('stored-value', $storage->removeToken('middag'));
        self::assertFalse($storage->hasToken('middag'));
        self::assertNull($storage->removeToken('middag'));
    }

    #[Test]
    public function theFirstTokenOpensTheSession(): void
    {
        $session = new Session(new MockArraySessionStorage());
        self::assertFalse($session->isStarted());

        (new SessionCsrfTokenStorage($session))->hasToken('middag');

        self::assertTrue($session->isStarted());
    }

    #[Test]
    public function aMissingTokenThrowsTheSymfonyException(): void
    {
        $this->expectException(TokenNotFoundException::class);

        (new SessionCsrfTokenStorage(new Session(new MockArraySessionStorage())))->getToken('missing');
    }

    #[Test]
    public function clearRemovesOnlyTheKeysUnderItsNamespace(): void
    {
        $session = new Session(new MockArraySessionStorage());
        $storage = new SessionCsrfTokenStorage($session);
        $storage->setToken('a', '1');
        $storage->setToken('https-a', '2');

        $session->set('other', 'kept');
        $session->set('_csrf_sibling', 'kept too');
        $session->set('_auth', ['id' => 7]);
        $session->getFlashBag()->add('success', 'kept as well');

        $storage->clear();

        self::assertFalse($storage->hasToken('a'));
        self::assertFalse($storage->hasToken('https-a'));
        self::assertSame(['other', '_csrf_sibling', '_auth'], array_keys($session->all()));
        self::assertSame(['success' => ['kept as well']], $session->getFlashBag()->peekAll());
    }

    #[Test]
    public function theNamespaceIsAnOptionWithTheStandaloneDefault(): void
    {
        $session = new Session(new MockArraySessionStorage());
        $storage = new SessionCsrfTokenStorage($session, 'component_csrf');
        $storage->setToken('middag', 'v');

        self::assertSame('v', $session->get('component_csrf/middag'));
        self::assertNull($session->get('_csrf/middag'));
        self::assertSame('_csrf', SessionCsrfTokenStorage::DEFAULT_NAMESPACE);

        $session->set('_csrf/middag', 'standalone');
        $storage->clear();

        self::assertSame('standalone', $session->get('_csrf/middag'), 'another namespace is not touched');
    }

    #[Test]
    public function anEmptyNamespaceIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new SessionCsrfTokenStorage(new Session(new MockArraySessionStorage()), '');
    }
}
