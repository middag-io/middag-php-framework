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

use Middag\Framework\Http\Security\AccessDefault;
use Middag\Framework\Kernel\Facade\AbstractFacade;
use Middag\Framework\Persistence\Model;
use Middag\Framework\Runtime\Internal\StandaloneBootstrap;
use Middag\Framework\Runtime\NoAuthenticator;
use Middag\Framework\Runtime\StandaloneApp;
use Middag\Framework\Shared\Util\Environment;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;

/**
 * The composition registers Symfony's URL generator over the compiled routes
 * and the current request context, so the controller base generates URLs.
 *
 * @internal
 */
#[CoversClass(StandaloneApp::class)]
#[CoversClass(StandaloneBootstrap::class)]
final class StandaloneUrlGeneratorTest extends TestCase
{
    private const string APP = __DIR__ . '/../Fixtures/ComposedApp';

    public static function setUpBeforeClass(): void
    {
        (new Filesystem())->remove(self::APP . '/var');
    }

    protected function tearDown(): void
    {
        Environment::reset();
        AbstractFacade::clearResolvedInstances();
        AbstractFacade::setFacadeContainer(null);
        Model::unsetEventDispatcher();
    }

    #[Test]
    public function redirectToRouteGeneratesThePathOfTheRoute(): void
    {
        $response = $this->app()->handle(Request::create('/go'));

        self::assertInstanceOf(RedirectResponse::class, $response);
        self::assertSame(302, $response->getStatusCode());
        self::assertSame('/items/7', $response->getTargetUrl());
    }

    #[Test]
    public function anAbsoluteUrlFollowsTheCurrentRequest(): void
    {
        $response = $this->app()->handle(Request::create('https://shop.example.test:8443/link'));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('https://shop.example.test:8443/items/7', $response->getContent());
    }

    private function app(): StandaloneApp
    {
        AbstractFacade::clearResolvedInstances();
        AbstractFacade::setFacadeContainer(null);
        Model::unsetEventDispatcher();

        return StandaloneApp::create(projectDir: self::APP, debug: true, authenticator: NoAuthenticator::None, accessDefault: AccessDefault::Public, environment: 'test');
    }
}
