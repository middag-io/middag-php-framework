<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Http\Session;

use LogicException;
use Middag\Framework\Http\Session\HostSession;
use Middag\Framework\Http\Session\SessionStorageFactory;
use Middag\Framework\Http\Session\SessionTarget;
use Middag\Framework\Tests\Http\Session\Fixture\ArrayHostSessionStorage;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\HttpFoundation\Session\Storage\NativeSessionStorage;

/**
 * @internal
 */
#[CoversClass(SessionStorageFactory::class)]
final class SessionStorageFactoryTest extends TestCase
{
    #[Test]
    public function theTestEnvironmentGetsTheMockStorageOnBothTargets(): void
    {
        foreach ([SessionTarget::Standalone, SessionTarget::Host] as $target) {
            $this->assertInstanceOf(MockArraySessionStorage::class, (new SessionStorageFactory($target, environment: 'test'))->create());
        }
    }

    #[Test]
    public function theExplicitOptionGetsTheMockStorage(): void
    {
        $this->assertInstanceOf(MockArraySessionStorage::class, (new SessionStorageFactory(SessionTarget::Standalone, mockStorage: true))->create());
    }

    #[Test]
    public function aHostGetsTheStorageTheAdapterSupplied(): void
    {
        $storage = new ArrayHostSessionStorage();

        $this->assertSame($storage, (new SessionStorageFactory(SessionTarget::Host, hostStorage: $storage))->create());
    }

    #[Test]
    public function aHostWithoutAStorageFailsLoud(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('HostSessionStorage');

        (new SessionStorageFactory(SessionTarget::Host))->create();
    }

    #[Test]
    public function theHostSessionRidesOnTheHostStorage(): void
    {
        $session = (new SessionStorageFactory(SessionTarget::Host, hostStorage: new ArrayHostSessionStorage()))->createSession();

        $this->assertInstanceOf(HostSession::class, $session);
    }

    #[Test]
    public function aMockOrNativeStorageGetsThePlainSession(): void
    {
        $session = (new SessionStorageFactory(SessionTarget::Standalone, environment: 'test'))->createSession();

        $this->assertSame(Session::class, $session::class);
    }

    #[Test]
    public function aCliSapiThatIsNeitherTestNorExplicitThrowsAndNamesTheOption(): void
    {
        $factory = new SessionStorageFactory(SessionTarget::Standalone, environment: 'prod', sapi: 'cli');

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('mock_storage');

        $factory->create();
    }

    #[Test]
    public function anActiveSessionOnTheStandaloneTargetThrows(): void
    {
        $factory = new SessionStorageFactory(
            SessionTarget::Standalone,
            sessionStatus: static fn (): int => \PHP_SESSION_ACTIVE,
            headersSent: static fn (): bool => false,
            sapi: 'cli-server',
        );

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('already active');

        $factory->create();
    }

    #[Test]
    public function headersAlreadySentOnAWebSapiThrow(): void
    {
        $factory = new SessionStorageFactory(
            SessionTarget::Standalone,
            sessionStatus: static fn (): int => \PHP_SESSION_NONE,
            headersSent: static fn (): bool => true,
            sapi: 'fpm-fcgi',
        );

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('Headers were already sent');

        $factory->create();
    }

    #[Test]
    public function aWebSapiWithNoSessionAndNoOutputGetsTheNativeStorage(): void
    {
        $factory = new SessionStorageFactory(
            SessionTarget::Standalone,
            sessionStatus: static fn (): int => \PHP_SESSION_NONE,
            headersSent: static fn (): bool => false,
            sapi: 'cli-server',
        );
        $only = \ini_get('session.use_only_cookies');
        $trans = \ini_get('session.use_trans_sid');

        try {
            $storage = $factory->create();
        } finally {
            \ini_set('session.use_only_cookies', (string) $only);
            \ini_set('session.use_trans_sid', (string) $trans);
        }

        $this->assertInstanceOf(NativeSessionStorage::class, $storage);
    }
}
