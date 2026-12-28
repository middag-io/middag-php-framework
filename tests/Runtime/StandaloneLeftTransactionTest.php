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
use Middag\Framework\Database\Internal\FailureReportingMiddleware;
use Middag\Framework\Http\Security\AccessDefault;
use Middag\Framework\Kernel\Container\TestServiceContainerPass;
use Middag\Framework\Kernel\Facade\AbstractFacade;
use Middag\Framework\Persistence\Model;
use Middag\Framework\Runtime\Internal\StandaloneBootstrap;
use Middag\Framework\Runtime\NoAuthenticator;
use Middag\Framework\Runtime\StandaloneApp;
use Middag\Framework\Shared\Util\Environment;
use Middag\Framework\Tests\Fixtures\MaintenanceApp\src\Note;
use Middag\Framework\Tests\Fixtures\MaintenanceApp\src\NoteHandler;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Messenger\MessageBusInterface;
use Throwable;

/**
 * The composition watches the transaction of a handling.
 *
 * @internal
 */
#[CoversClass(StandaloneBootstrap::class)]
final class StandaloneLeftTransactionTest extends TestCase
{
    private const string APP = __DIR__ . '/../Fixtures/MaintenanceApp';

    protected function setUp(): void
    {
        (new Filesystem())->remove(self::APP . '/var');
        NoteHandler::$handled = [];
    }

    protected function tearDown(): void
    {
        NoteHandler::$while = null;
        AbstractFacade::clearResolvedInstances();
        AbstractFacade::setFacadeContainer(null);
        Model::unsetEventDispatcher();
        Environment::reset();
        Request::setTrustedHosts([]);
        (new Filesystem())->remove(self::APP . '/var');
    }

    #[Test]
    public function aHandlerThatLeavesATransactionOpenFails(): void
    {
        $app = StandaloneApp::create(
            projectDir: self::APP,
            debug: false,
            authenticator: NoAuthenticator::None,
            accessDefault: AccessDefault::Public,
            environment: 'test',
            trustedHosts: ['^localhost$'],
            transports: ['async' => 'sync://'],
            databaseUrl: 'pdo-sqlite:///:memory:',
        );
        $services = $app->container()->get(TestServiceContainerPass::ID);
        self::assertInstanceOf(ContainerInterface::class, $services);
        $connection = $services->get(Connection::class);
        self::assertInstanceOf(Connection::class, $connection);
        self::assertInstanceOf(FailureReportingMiddleware::class, $connection->getConfiguration()->getMiddlewares()[0]);
        NoteHandler::$while = static fn () => $connection->beginTransaction();

        try {
            $bus = $services->get(MessageBusInterface::class);
            self::assertInstanceOf(MessageBusInterface::class, $bus);
            $bus->dispatch(new Note(1));
            self::fail('The handling was answered as done.');
        } catch (Throwable $failure) {
            self::assertStringContainsString('left a transaction open', $failure->getMessage());
        }

        self::assertSame(0, $connection->getTransactionNestingLevel());
    }
}
