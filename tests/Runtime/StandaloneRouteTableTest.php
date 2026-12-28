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

use InvalidArgumentException;
use LogicException;
use Middag\Framework\Http\Security\AccessDefault;
use Middag\Framework\Runtime\Container\RouteTablePass;
use Middag\Framework\Runtime\NoAuthenticator;
use Middag\Framework\Runtime\StandaloneApp;
use Middag\Framework\Shared\Util\Environment;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\Request;

/**
 * @internal
 */
#[CoversClass(RouteTablePass::class)]
final class StandaloneRouteTableTest extends TestCase
{
    private const string APP = __DIR__ . '/../Fixtures/BrokenRoutesApp';

    protected function tearDown(): void
    {
        Request::setTrustedHosts([]);
        Environment::reset();
        (new Filesystem())->remove(self::APP . '/var');
    }

    #[Test]
    public function theStartNamesEachRouteThatCannotWork(): void
    {
        try {
            StandaloneApp::create(
                projectDir: self::APP,
                debug: false,
                authenticator: NoAuthenticator::None,
                accessDefault: AccessDefault::Public,
                environment: 'prod',
                trustedHosts: ['^localhost$'],
            );
            self::fail('The application started.');
        } catch (InvalidArgumentException $error) {
            self::assertStringContainsString('has 3 errors', $error->getMessage());
            self::assertStringContainsString('Route "static": the action', $error->getMessage());
            self::assertStringContainsString('Route "repeated" of', $error->getMessage());
            self::assertStringContainsString('Route "long" of', $error->getMessage());
            self::assertInstanceOf(LogicException::class, $error->getPrevious());
        }
    }
}
