<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Runtime;

use Doctrine\DBAL\Connection;
use Middag\Framework\Http\Security\AccessDefault;
use Middag\Framework\Runtime\NoAuthenticator;
use Middag\Framework\Runtime\StandaloneApp;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Lock\LockFactory;

/**
 * doctrine/dbal is a require-dev and a suggest: a composition without
 * `databaseUrl` compiles, serves a request and runs its console without
 * loading a Doctrine DBAL class. The test runs in its own process, where
 * every autoloader skips the `Doctrine\DBAL\` classes, as if the package
 * were not installed.
 *
 * @internal
 */
#[CoversClass(StandaloneApp::class)]
final class StandaloneWithoutDbalTest extends TestCase
{
    private const string APP = __DIR__ . '/../Fixtures/App';

    #[Test]
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function aCompositionWithoutADatabaseUrlNeverLoadsDoctrineDbal(): void
    {
        self::hide('Doctrine\DBAL\\');

        self::assertFalse(class_exists(Connection::class), 'the simulation hides doctrine/dbal');

        (new Filesystem())->remove(self::APP . '/var');

        $app = StandaloneApp::create(
            projectDir: self::APP,
            authenticator: NoAuthenticator::None,
            debug: true,
            accessDefault: AccessDefault::Public,
            environment: 'test',
        );

        self::assertSame(200, $app->handle(Request::create('http://localhost/'))->getStatusCode());
        self::assertTrue($app->console()->has('middag:rate-limiter:prune'));
        self::assertSame([], array_values(array_filter(
            [...get_declared_classes(), ...get_declared_interfaces()],
            static fn (string $class): bool => str_starts_with($class, 'Doctrine\DBAL\\'),
        )));
    }

    /**
     * The lock is for a schedule with no host. An application that has none does
     * not install it.
     */
    #[Test]
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function aCompositionWithNoScheduleNeverLoadsTheLock(): void
    {
        self::hide('Symfony\Component\Lock\\');

        self::assertFalse(class_exists(LockFactory::class), 'the simulation hides symfony/lock');

        (new Filesystem())->remove(self::APP . '/var');

        $app = StandaloneApp::create(
            projectDir: self::APP,
            authenticator: NoAuthenticator::None,
            debug: true,
            accessDefault: AccessDefault::Public,
            environment: 'test',
        );

        self::assertSame(200, $app->handle(Request::create('http://localhost/'))->getStatusCode());

        foreach ($app->console()->all() as $name => $command) {
            self::assertNotSame('', $command->getSynopsis(), $name);
        }

        self::assertFalse(class_exists(LockFactory::class, false));
    }

    /**
     * From here on, every loader skips the namespace: a class_exists() probe
     * answers false, as it does when the package is not installed.
     */
    private static function hide(string $namespace): void
    {
        foreach (spl_autoload_functions() as $loader) {
            spl_autoload_unregister($loader);
            spl_autoload_register(static function (string $class) use ($loader, $namespace): void {
                if (!str_starts_with($class, $namespace)) {
                    $loader($class);
                }
            });
        }
    }
}
