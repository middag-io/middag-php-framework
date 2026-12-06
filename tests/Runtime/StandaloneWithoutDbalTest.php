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
        // Every loader now skips Doctrine DBAL: a class_exists() probe answers
        // false, as it does when the package is not installed.
        foreach (spl_autoload_functions() as $loader) {
            spl_autoload_unregister($loader);
            spl_autoload_register(static function (string $class) use ($loader): void {
                if (!str_starts_with($class, 'Doctrine\DBAL\\')) {
                    $loader($class);
                }
            });
        }

        self::assertFalse(class_exists(Connection::class), 'the simulation hides doctrine/dbal');

        (new Filesystem())->remove(self::APP . '/var');

        $app = StandaloneApp::create(
            projectDir: self::APP,
            debug: true,
            authenticator: NoAuthenticator::None,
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
}
