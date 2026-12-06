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
use Middag\Framework\Runtime\NoAuthenticator;
use Middag\Framework\Runtime\StandaloneApp;
use Middag\Framework\Shared\Util\Environment;
use Middag\Framework\Tests\Fixtures\App\Module\ReportsModule;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;

/**
 * A module of the `modules` option composes on the same builder: its
 * extension and its compiler pass are applied in the compiled container, and
 * its controller, found by the one discovery over its directory, answers.
 *
 * @internal
 */
#[CoversClass(StandaloneApp::class)]
final class StandaloneModuleCompositionTest extends TestCase
{
    protected function tearDown(): void
    {
        Request::setTrustedProxies([], -1);
        Request::setTrustedHosts([]);
        Environment::reset();
        AbstractFacade::clearResolvedInstances();
        AbstractFacade::setFacadeContainer(null);
        Model::unsetEventDispatcher();
    }

    #[Test]
    public function theModuleExtensionAndPassAreAppliedAndItsRouteAnswers(): void
    {
        $app = StandaloneApp::create(
            projectDir: __DIR__ . '/../Fixtures/App',
            debug: true,
            authenticator: NoAuthenticator::None,
            accessDefault: AccessDefault::Public,
            environment: 'test',
            modules: [ReportsModule::class],
        );

        $response = $app->handle(Request::create('http://localhost/reports'));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('Reports (compiled)', $response->getContent(), 'the extension set the title and the pass compiled the heading');
    }

    #[Test]
    public function withoutTheModuleItsRouteIsNotRegistered(): void
    {
        $app = StandaloneApp::create(
            projectDir: __DIR__ . '/../Fixtures/App',
            debug: true,
            authenticator: NoAuthenticator::None,
            accessDefault: AccessDefault::Public,
            environment: 'test',
        );

        self::assertSame(404, $app->handle(Request::create('http://localhost/reports'))->getStatusCode());
    }
}
