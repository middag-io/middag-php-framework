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
use Middag\Framework\Bus\Console\ConsumeMessagesCommand;
use Middag\Framework\Bus\DependencyInjection\RecurringCommandPass;
use Middag\Framework\Http\Security\AccessDefault;
use Middag\Framework\Kernel\Facade\AbstractFacade;
use Middag\Framework\Persistence\Model;
use Middag\Framework\Runtime\NoAuthenticator;
use Middag\Framework\Runtime\StandaloneApp;
use Middag\Framework\Shared\Util\Environment;
use Middag\Framework\Tests\Fixtures\App\ConsoleEvents\ConsoleErrorRecorder;
use Middag\Framework\Tests\Fixtures\App\ConsoleEvents\ConsoleEventsModule;
use Middag\Framework\Tests\Fixtures\App\ConsoleEvents\FailingConsoleCommand;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\LazyCommand;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\NullOutput;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Messenger\Command\FailedMessagesRemoveCommand;
use Symfony\Component\Messenger\Command\FailedMessagesRetryCommand;
use Symfony\Component\Messenger\Command\FailedMessagesShowCommand;
use Symfony\Component\Messenger\Command\SetupTransportsCommand;
use Symfony\Component\Messenger\Command\StatsCommand;
use Symfony\Component\Messenger\Command\StopWorkersCommand;
use Symfony\Component\Scheduler\Command\DebugCommand;

/**
 * The console of the composition lists Symfony's own Messenger and Scheduler
 * commands, each the exact class, read through the container command loader,
 * and runs them on the container's event dispatcher, so the `ConsoleEvents`
 * aliases the framework registers reach a listener.
 *
 * @internal
 */
#[CoversClass(StandaloneApp::class)]
final class StandaloneConsoleTest extends TestCase
{
    protected function setUp(): void
    {
        ConsoleErrorRecorder::reset();
    }

    protected function tearDown(): void
    {
        ConsoleErrorRecorder::reset();
        Request::setTrustedProxies([], -1);
        Request::setTrustedHosts([]);
        Environment::reset();
        AbstractFacade::clearResolvedInstances();
        AbstractFacade::setFacadeContainer(null);
        Model::unsetEventDispatcher();
    }

    #[Test]
    public function theConsoleListsTheMessengerAndSchedulerCommands(): void
    {
        $console = StandaloneApp::create(
            projectDir: __DIR__ . '/../Fixtures/App',
            authenticator: NoAuthenticator::None,
            debug: true,
            accessDefault: AccessDefault::Public,
            environment: 'test',
        )->console();

        foreach ([
            'messenger:consume' => ConsumeMessagesCommand::class,
            'messenger:failed:show' => FailedMessagesShowCommand::class,
            'messenger:failed:retry' => FailedMessagesRetryCommand::class,
            'messenger:failed:remove' => FailedMessagesRemoveCommand::class,
            'messenger:setup-transports' => SetupTransportsCommand::class,
            'messenger:stats' => StatsCommand::class,
            'messenger:stop-workers' => StopWorkersCommand::class,
            'debug:scheduler' => DebugCommand::class,
        ] as $name => $class) {
            self::assertTrue($console->has($name), $name);
            $command = $console->find($name);
            self::assertSame($class, ($command instanceof LazyCommand ? $command->getCommand() : $command)::class, $name);
        }
    }

    #[Test]
    public function theConsoleRunsOnTheContainerEventDispatcher(): void
    {
        $console = StandaloneApp::create(
            projectDir: __DIR__ . '/../Fixtures/App',
            authenticator: NoAuthenticator::None,
            debug: true,
            accessDefault: AccessDefault::Public,
            environment: 'test',
            modules: [ConsoleEventsModule::class],
        )->console();

        $console->setAutoExit(false);
        $console->setCatchExceptions(true);

        $status = $console->run(new ArrayInput(['command' => FailingConsoleCommand::NAME]), new NullOutput());

        self::assertNotSame(0, $status, 'the fixture command throws, so the run fails');
        self::assertContains('command:' . FailingConsoleCommand::NAME, ConsoleErrorRecorder::$seen, 'console.command never fired');
        self::assertContains('error:' . FailingConsoleCommand::MESSAGE, ConsoleErrorRecorder::$seen, 'console.error never fired');
        self::assertContains('terminate:' . $status, ConsoleErrorRecorder::$seen, 'console.terminate never fired');
    }

    /**
     * @param array<string, string> $options
     */
    #[Test]
    #[DataProvider('timezones')]
    public function aScheduleWithNoZoneRunsInTheOneOfTheApplication(array $options, string $expected): void
    {
        $app = StandaloneApp::create(...$options + [
            'projectDir' => __DIR__ . '/../Fixtures/App',
            'debug' => true,
            'authenticator' => NoAuthenticator::None,
            'accessDefault' => AccessDefault::Public,
            'environment' => 'test',
        ]);

        self::assertSame($expected, $app->container()->getParameter(RecurringCommandPass::TIMEZONE_PARAMETER));
    }

    /**
     * @return iterable<string, array{array<string, string>, string}>
     */
    public static function timezones(): iterable
    {
        yield 'nothing said' => [[], 'UTC'];

        yield 'the zone of the application' => [['scheduleTimezone' => 'America/Sao_Paulo'], 'America/Sao_Paulo'];
    }

    #[Test]
    public function aScheduleTimezoneThatDoesNotExistIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('"scheduleTimezone"');

        StandaloneApp::create(
            projectDir: __DIR__ . '/../Fixtures/App',
            authenticator: NoAuthenticator::None,
            debug: true,
            accessDefault: AccessDefault::Public,
            environment: 'test',
            scheduleTimezone: 'Mars/Olympus',
        );
    }

    #[Test]
    public function noStandaloneRuntime(): void
    {
        self::assertFalse(class_exists('Middag\Framework\Runtime\StandaloneRuntime'));
        self::assertFalse(class_exists('Middag\Framework\Runtime\ServiceMap'));
    }
}
