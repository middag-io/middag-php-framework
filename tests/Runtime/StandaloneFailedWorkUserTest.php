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

use Middag\Framework\Bus\Context\Impersonation;
use Middag\Framework\Bus\Context\UserContextStamp;
use Middag\Framework\Bus\Worker\FailedWork;
use Middag\Framework\Http\Auth\ActingUser;
use Middag\Framework\Http\Security\AccessDefault;
use Middag\Framework\Kernel\Container\TestServiceContainerPass;
use Middag\Framework\Kernel\Facade\AbstractFacade;
use Middag\Framework\Persistence\Model;
use Middag\Framework\Runtime\NoAuthenticator;
use Middag\Framework\Runtime\StandaloneApp;
use Middag\Framework\Shared\Util\Environment;
use Middag\Framework\Tests\Fixtures\MaintenanceApp\src\Note;
use Middag\Framework\Tests\Fixtures\MaintenanceApp\src\NoteHandler;
use Monolog\Handler\TestHandler;
use Monolog\Logger;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use RuntimeException;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\NullOutput;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * The line that tells that a work of the queue failed is the one that somebody
 * looks for, and it said nobody: it is written after the handling.
 *
 * @internal
 */
#[CoversClass(FailedWork::class)]
#[CoversClass(ActingUser::class)]
final class StandaloneFailedWorkUserTest extends TestCase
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
    public function theLinesOfAFailureSayInWhoseNameTheWorkWasDone(): void
    {
        $lines = new TestHandler();
        $app = StandaloneApp::create(
            projectDir: self::APP,
            authenticator: NoAuthenticator::None,
            debug: true,
            accessDefault: AccessDefault::Public,
            environment: 'test',
            logger: new Logger('app', [$lines]),
            transports: ['async' => 'in-memory://', 'failed' => 'in-memory://'],
            failureTransport: 'failed',
        );
        $services = $app->container()->get(TestServiceContainerPass::ID);
        self::assertInstanceOf(ContainerInterface::class, $services);
        $bus = $services->get(MessageBusInterface::class);
        self::assertInstanceOf(MessageBusInterface::class, $bus);
        NoteHandler::$while = static function (): void {
            if (end(NoteHandler::$handled) < 3) {
                throw new RuntimeException('refused');
            }
        };

        $bus->dispatch(new Note(1), [new UserContextStamp(7, new Impersonation(2))]);
        $bus->dispatch(new Note(2), [new UserContextStamp(null)]);
        $bus->dispatch(new Note(3), [new UserContextStamp(9)]);
        $console = $app->console();
        $console->setAutoExit(false);
        $console->run(new ArrayInput(['command' => 'messenger:consume', 'receivers' => ['async'], '--stop-when-empty' => true, '--no-reset' => null]), new NullOutput());

        $failures = [];

        foreach ($lines->getRecords() as $record) {
            if (str_starts_with($record->message, 'Error thrown while handling message')) {
                $failures[] = array_intersect_key($record->context['_trace'], ['actorId' => 1, 'onBehalfOfId' => 1]);
            }
        }

        self::assertSame([1, 2, 3], NoteHandler::$handled);
        self::assertSame([['actorId' => 2, 'onBehalfOfId' => 7], []], $failures);

        $user = $services->get(FailedWork::class);
        self::assertInstanceOf(FailedWork::class, $user);
        self::assertNull($user->user(), 'the next work does not have the person of this one');
    }
}
