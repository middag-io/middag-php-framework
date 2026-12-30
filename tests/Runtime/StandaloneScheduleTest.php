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

use LogicException;
use Middag\Framework\Http\Security\AccessDefault;
use Middag\Framework\Runtime\NoAuthenticator;
use Middag\Framework\Runtime\ScheduleOptions;
use Middag\Framework\Runtime\StandaloneApp;
use Middag\Framework\Shared\Util\Environment;
use Middag\Framework\Tests\Fixture\HostQueue\ArrayLogger;
use Middag\Framework\Tests\Fixtures\QueuedScheduleApp\src\QueuedTickHandler;
use Middag\Framework\Tests\Fixtures\ScheduleApp\src\TickHandler;
use PDO;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Lock\Key;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;
use Throwable;

/**
 * The schedules of an application with no host: they start only when it says
 * where to keep the turn and the state, and nothing else needs to know.
 *
 * @internal
 */
#[CoversClass(StandaloneApp::class)]
#[CoversClass(ScheduleOptions::class)]
final class StandaloneScheduleTest extends TestCase
{
    protected function setUp(): void
    {
        TickHandler::$runs = 0;
    }

    protected function tearDown(): void
    {
        Request::setTrustedProxies([], -1);
        Request::setTrustedHosts([]);
        Environment::reset();
    }

    #[Test]
    public function withoutTheOptionTheScheduleDoesNotStartAndTheErrorSaysWhatToPass(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('schedule: new ScheduleOptions($lock, $state)');

        $this->runCommand('messenger:consume', ['receivers' => ['scheduler_default'], '--time-limit' => 2]);
    }

    #[Test]
    public function withoutTheOptionTheRestOfTheApplicationWorks(): void
    {
        self::assertStringContainsString('TickCommand', $this->runCommand('debug:scheduler'));
        $this->runCommand('messenger:setup-transports');

        self::assertSame(404, $this->app()->handle(Request::create('/nothing'))->getStatusCode());
    }

    #[Test]
    public function withTheOptionTheScheduleRuns(): void
    {
        $this->runCommand('messenger:consume', ['receivers' => ['scheduler_default'], '--limit' => 1, '--sleep' => 0.05, '--time-limit' => 10], new ScheduleOptions(new LockFactory(new InMemoryStore()), new ArrayAdapter()));

        self::assertSame(1, TickHandler::$runs);
    }

    #[Test]
    public function aRunByHandHasTheTurnOfTheSchedule(): void
    {
        $store = new class extends InMemoryStore {
            public int $taken = 0;

            public function save(Key $key): void
            {
                ++$this->taken;
                parent::save($key);
            }
        };

        $this->runCommand('middag:recurring:run', ['recurring' => 'TickCommand'], new ScheduleOptions(new LockFactory($store), new ArrayAdapter()));

        self::assertSame([1, 1], [TickHandler::$runs, $store->taken]);
    }

    #[Test]
    public function aRunThatGoesToAQueueKeepsTheTurnUntilItsWorkerEndsIt(): void
    {
        QueuedTickHandler::$runs = 0;
        $file = (string) tempnam(sys_get_temp_dir(), 'mfw-schedule-');
        $logger = new ArrayLogger();
        $state = new ArrayAdapter();
        // Each process ends before the next one starts, and its locks end with it.
        $process = static function (string $command, array $input = []) use ($file, $logger, $state): void {
            $console = StandaloneApp::create(
                projectDir: __DIR__ . '/../Fixtures/QueuedScheduleApp',
                authenticator: NoAuthenticator::None,
                debug: true,
                accessDefault: AccessDefault::Public,
                environment: 'test',
                logger: $logger,
                transports: ['async' => 'doctrine://default', 'failed' => 'doctrine://default?queue_name=failed'],
                failureTransport: 'failed',
                databaseUrl: 'pdo-sqlite:///' . $file,
                schedule: new ScheduleOptions(new LockFactory(new InMemoryStore()), $state),
            )->console();
            $console->setAutoExit(false);
            $console->setCatchExceptions(false);
            $console->run(new ArrayInput(['command' => $command] + $input), new BufferedOutput());
        };
        $rows = static fn (): int => (int) (new PDO('sqlite:' . $file))->query('SELECT COUNT(*) FROM messenger_messages')->fetchColumn();
        $skipped = static fn (): array => array_filter($logger->messages('warning'), static fn (string $line): bool => str_contains($line, 'was skipped'));

        try {
            $process('messenger:setup-transports');
            $database = new PDO('sqlite:' . $file);
            $database->exec("CREATE TRIGGER refuse BEFORE INSERT ON messenger_messages BEGIN SELECT RAISE(ABORT, 'full'); END");

            try {
                $process('messenger:consume', ['receivers' => ['scheduler_default'], '--limit' => 1, '--sleep' => 0.05, '--time-limit' => 10]);
            } catch (Throwable) {
                // How the worker ends is not what this test is about.
            }

            $database->exec('DROP TRIGGER refuse');
            self::assertSame([], $skipped(), 'the run that was not sent gave its turn back');

            // Due at each second, so 3 seconds with no worker of the queue have more than one.
            $process('messenger:consume', ['receivers' => ['scheduler_default'], '--sleep' => 0.05, '--time-limit' => 3]);

            self::assertSame(1, $rows());
            self::assertNotSame([], $skipped());

            $process('messenger:consume', ['receivers' => ['async'], '--limit' => 1, '--time-limit' => 10]);

            self::assertSame([1, 0], [QueuedTickHandler::$runs, $rows()]);

            $process('messenger:consume', ['receivers' => ['scheduler_default'], '--limit' => 1, '--sleep' => 0.05, '--time-limit' => 10]);

            self::assertSame(1, $rows(), 'the work ended, so the next one started');
        } finally {
            @unlink($file);
        }
    }

    /**
     * @param array<string, mixed> $input
     */
    private function runCommand(string $command, array $input = [], ?ScheduleOptions $schedule = null): string
    {
        $console = $this->app($schedule)->console();
        $console->setAutoExit(false);
        $console->setCatchExceptions(false);
        $output = new BufferedOutput();
        $console->run(new ArrayInput(['command' => $command] + $input), $output);

        return $output->fetch();
    }

    private function app(?ScheduleOptions $schedule = null): StandaloneApp
    {
        return StandaloneApp::create(
            projectDir: __DIR__ . '/../Fixtures/ScheduleApp',
            authenticator: NoAuthenticator::None,
            debug: true,
            accessDefault: AccessDefault::Public,
            environment: 'test',
            logger: new NullLogger(),
            schedule: $schedule,
        );
    }
}
