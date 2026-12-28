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
use Middag\Framework\Tests\Fixtures\OwnManagerApp\src\ProjectTransactionManager;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

/**
 * An application that binds its own transaction manager, and keeps the
 * connection of the composition.
 *
 * @internal
 */
#[CoversClass(StandaloneBootstrap::class)]
final class StandaloneOwnTransactionManagerTest extends TestCase
{
    private const string APP = __DIR__ . '/../Fixtures/OwnManagerApp';

    protected function setUp(): void
    {
        (new Filesystem())->remove(self::APP . '/var');
    }

    protected function tearDown(): void
    {
        Environment::reset();
        AbstractFacade::clearResolvedInstances();
        AbstractFacade::setFacadeContainer(null);
        Model::unsetEventDispatcher();
        (new Filesystem())->remove(self::APP . '/var');
    }

    #[Test]
    public function theManagerOfTheApplicationWins(): void
    {
        $app = StandaloneApp::create(
            projectDir: self::APP,
            debug: true,
            authenticator: NoAuthenticator::None,
            accessDefault: AccessDefault::Public,
            environment: 'test',
            databaseUrl: 'pdo-sqlite:///:memory:',
        );

        self::assertInstanceOf(ProjectTransactionManager::class, $app->container()->get('test.transactions'));
    }
}
