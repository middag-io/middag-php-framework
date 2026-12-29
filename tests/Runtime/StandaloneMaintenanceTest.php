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

use DateTimeImmutable;
use InvalidArgumentException;
use Middag\Framework\Bus\Console\ConsumeMessagesCommand;
use Middag\Framework\Bus\Worker\StopWorkerOnMaintenanceListener;
use Middag\Framework\Exception\MiddagInfrastructureException;
use Middag\Framework\Http\EventListener\MaintenanceListener;
use Middag\Framework\Http\Security\AccessDefault;
use Middag\Framework\Kernel\Bootstrap\FileMaintenanceGate;
use Middag\Framework\Kernel\Bootstrap\MaintenanceStop;
use Middag\Framework\Kernel\Contract\MaintenanceGateInterface;
use Middag\Framework\Kernel\Facade\AbstractFacade;
use Middag\Framework\Persistence\Model;
use Middag\Framework\Runtime\Internal\MaintenanceOffCommand;
use Middag\Framework\Runtime\Internal\MaintenanceOnCommand;
use Middag\Framework\Runtime\Internal\StandaloneBootstrap;
use Middag\Framework\Runtime\Internal\SystemAccount;
use Middag\Framework\Runtime\NoAuthenticator;
use Middag\Framework\Runtime\StandaloneApp;
use Middag\Framework\Shared\Util\Environment;
use Middag\Framework\Tests\Bus\Command\Fixture\RecordingLogger;
use Middag\Framework\Tests\Fixtures\CapabilityApp\Module\Source\MemorySource;
use Middag\Framework\Tests\Fixtures\CapabilityApp\Module\Source\SourceModule;
use Middag\Framework\Tests\Fixtures\MaintenanceApp\src\NoteHandler;
use Middag\Framework\Tests\Fixtures\MaintenanceApp\src\PageController;
use Middag\Framework\Tests\Http\Support\StubAuthenticator;
use PDO;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The planned stop of an application with no host: the same for a page and for
 * the worker, and who administers goes on.
 *
 * @internal
 */
#[CoversClass(MaintenanceListener::class)]
#[CoversClass(MaintenanceStop::class)]
#[CoversClass(FileMaintenanceGate::class)]
#[CoversClass(ConsumeMessagesCommand::class)]
#[CoversClass(StopWorkerOnMaintenanceListener::class)]
#[CoversClass(MaintenanceOffCommand::class)]
#[CoversClass(MaintenanceOnCommand::class)]
#[CoversClass(StandaloneBootstrap::class)]
#[CoversClass(SystemAccount::class)]
#[CoversClass(StandaloneApp::class)]
final class StandaloneMaintenanceTest extends TestCase
{
    private const string APP = __DIR__ . '/../Fixtures/MaintenanceApp';

    private string $directory;

    private FileMaintenanceGate $gate;

    private RecordingLogger $logger;

    protected function setUp(): void
    {
        (new Filesystem())->remove(self::APP . '/var');
        $this->directory = sys_get_temp_dir() . '/middag-maintenance-' . bin2hex(random_bytes(6));
        mkdir($this->directory);
        $this->gate = new FileMaintenanceGate($this->directory . '/maintenance');
        $this->logger = new RecordingLogger();
        PageController::$reached = [];
        NoteHandler::$handled = [];
        NoteHandler::$while = null;
        MemorySource::$capabilities = [];
    }

    protected function tearDown(): void
    {
        NoteHandler::$while = null;
        AbstractFacade::clearResolvedInstances();
        AbstractFacade::setFacadeContainer(null);
        Model::unsetEventDispatcher();
        Environment::reset();
        // The composition sets the trusted hosts of the whole process.
        Request::setTrustedHosts([]);
        (new Filesystem())->remove([$this->directory, self::APP . '/var']);
    }

    #[Test]
    public function everyRouteAnswers503UntilTheMaintenanceIsLifted(): void
    {
        $app = $this->app($this->gate);
        self::assertSame(200, $this->ask($app, '/')->getStatusCode());

        $this->gate->declare('new version', 'ada', new DateTimeImmutable('+10 minutes'));
        $stopped = $this->ask($app, '/');

        self::assertSame(503, $stopped->getStatusCode());
        self::assertGreaterThan(500, (int) $stopped->headers->get('Retry-After'));
        self::assertSame(503, $this->ask($app, '/', 'POST')->getStatusCode());

        $this->gate->lift();
        self::assertSame(200, $this->ask($app, '/')->getStatusCode());
        self::assertSame(['home', 'home'], PageController::$reached);
    }

    #[Test]
    public function onlyWhoHoldsTheCapabilityGoesOnAlsoByPost(): void
    {
        touch($this->gate->path);
        $app = $this->app($this->gate, new StubAuthenticator(true), 'app:maintain');

        MemorySource::$capabilities = [1 => ['app:read']];
        self::assertSame(503, $this->ask($app, '/', 'POST')->getStatusCode());
        self::assertSame(503, $this->ask($app, '/')->getStatusCode());
        MemorySource::$capabilities = null;
        self::assertSame(503, $this->ask($app, '/', 'POST')->getStatusCode(), 'a store that cannot be read lets nobody pass');
        self::assertSame([], PageController::$reached);

        MemorySource::$capabilities = [1 => ['app:maintain']];
        self::assertSame(200, $this->ask($app, '/', 'POST')->getStatusCode());
    }

    #[Test]
    public function theLoginPathStaysOpenAndAStrangerDoesNotPass(): void
    {
        touch($this->gate->path);
        MemorySource::$capabilities = [1 => ['app:maintain']];
        $app = $this->app($this->gate, new StubAuthenticator(false), 'app:maintain');

        self::assertSame(200, $this->ask($app, '/login')->getStatusCode());
        self::assertSame(503, $this->ask($app, '/', 'POST')->getStatusCode());
    }

    #[Test]
    public function aGateThatCannotAnswerStandsTheApplicationDown(): void
    {
        $app = $this->app(new class implements MaintenanceGateInterface {
            public function isUnderMaintenance(): bool
            {
                throw new RuntimeException('no answer');
            }
        });

        self::assertSame(503, $this->ask($app, '/')->getStatusCode());
        self::assertStringContainsString('could not answer', $this->logged());
    }

    #[Test]
    public function aRunningWorkerFinishesItsMessageAndTheNextKeepsItsTries(): void
    {
        $app = $this->app($this->gate);
        $this->ask($app, '/send');
        NoteHandler::$while = fn (): bool => touch($this->gate->path);

        self::assertSame(0, $this->console($app, ['command' => 'messenger:consume', 'receivers' => ['async'], '--time-limit' => 10]));
        self::assertSame([1], NoteHandler::$handled);
        $left = $this->queued();
        self::assertCount(1, $left);

        // One started during the maintenance waits, takes nothing and leaves with 0.
        $started = time();
        self::assertSame(0, $this->console($app, ['command' => 'messenger:consume', 'receivers' => ['async'], '--time-limit' => 2]));
        self::assertGreaterThanOrEqual(1, time() - $started);
        self::assertSame([1], NoteHandler::$handled);
        self::assertSame($left, $this->queued(), 'the message was not even touched');

        // One that runs only until the queue is empty does not wait.
        $started = time();
        self::assertSame(0, $this->console($app, ['command' => 'messenger:consume', 'receivers' => ['async'], '--stop-when-empty' => true, '--time-limit' => 30]));
        self::assertLessThan(10, time() - $started);
        self::assertSame($left, $this->queued());

        NoteHandler::$while = null;
        $this->gate->lift();
        $this->console($app, ['command' => 'messenger:consume', 'receivers' => ['async'], '--stop-when-empty' => true]);
        self::assertSame([1, 2], NoteHandler::$handled);
    }

    #[Test]
    public function aWaitingWorkerLeavesWhenTheMaintenanceEnds(): void
    {
        $gate = new class implements MaintenanceGateInterface {
            public int $asked = 0;

            public function isUnderMaintenance(): bool
            {
                return ++$this->asked < 3;
            }
        };
        $app = $this->app($gate);
        $this->ask($app, '/send');
        $gate->asked = 0;

        self::assertSame(0, $this->console($app, ['command' => 'messenger:consume', 'receivers' => ['async']]));
        self::assertSame(3, $gate->asked);
        self::assertSame([], NoteHandler::$handled);
    }

    #[Test]
    public function theCommandsDeclareWhoWhyAndUntilWhen(): void
    {
        $app = $this->app($this->gate);

        self::assertSame(2, $this->console($app, ['command' => 'maintenance:on', '--reason' => 'new version']), 'no end, no maintenance');
        self::assertSame(2, $this->console($app, ['command' => 'maintenance:on', '--until' => '+5 minutes']));
        self::assertFalse($this->gate->isUnderMaintenance());

        self::assertSame(0, $this->console($app, ['command' => 'maintenance:on', '--reason' => 'new version', '--until' => '+5 minutes', '--by' => 'ada']));
        self::assertTrue($this->gate->isUnderMaintenance());
        self::assertNotNull($this->gate->until());
        self::assertStringContainsString('Maintenance declared by', $this->logged());

        self::assertSame(0, $this->console($app, ['command' => 'maintenance:off']));
        self::assertFalse($this->gate->isUnderMaintenance());
        self::assertStringContainsString('Maintenance lifted', $this->logged());

        // Without --by, the log names the account that ran the command.
        $account = posix_getpwuid(posix_geteuid())['name'] ?? '';
        $this->console($app, ['command' => 'maintenance:on', '--reason' => 'again', '--until' => '+5 minutes']);
        self::assertStringContainsString('"by": "' . $account . '"', (string) file_get_contents($this->gate->path));
        self::assertSame(2, $this->console($app, ['command' => 'maintenance:on', '--reason' => 'again', '--until' => 'no time at all']));
    }

    #[Test]
    public function aMaintenancePastItsEndGoesOnAndSaysSo(): void
    {
        $this->gate->declare('new version', 'ada', new DateTimeImmutable('-1 minute'));
        $app = $this->app($this->gate);
        $answer = $this->ask($app, '/');

        self::assertSame(503, $answer->getStatusCode());
        self::assertSame('300', $answer->headers->get('Retry-After'));
        self::assertStringContainsString('past its declared end', $this->logged());
    }

    #[Test]
    public function aPathThatIsNotAbsoluteAndAFileThatCannotBeChangedAreRefused(): void
    {
        try {
            new FileMaintenanceGate('maintenance');
            self::fail('A relative path was accepted.');
        } catch (InvalidArgumentException $invalid) {
            self::assertStringContainsString('absolute', $invalid->getMessage());
        }

        try {
            (new FileMaintenanceGate($this->directory . '/no/such/place'))->declare('new version', 'ada', new DateTimeImmutable('+1 minute'));
            self::fail('A file that cannot be written was declared.');
        } catch (MiddagInfrastructureException $unwritten) {
            self::assertStringContainsString('could not be written', $unwritten->getMessage());
        }

        // A directory is there and is not removed as a file is.
        $this->expectException(MiddagInfrastructureException::class);
        (new FileMaintenanceGate($this->directory))->lift();
    }

    #[Test]
    public function theCapabilityNeedsTheMaintenance(): void
    {
        $this->expectException(InvalidArgumentException::class);

        StandaloneApp::create(projectDir: self::APP, authenticator: NoAuthenticator::None, debug: false, accessDefault: AccessDefault::Public, environment: 'test', trustedHosts: ['^localhost$'], maintenanceCapability: 'app:maintain');
    }

    private function app(MaintenanceGateInterface $gate, ?StubAuthenticator $authenticator = null, ?string $capability = null): StandaloneApp
    {
        return StandaloneApp::create(
            projectDir: self::APP,
            authenticator: $authenticator ?? NoAuthenticator::None,
            debug: false,
            accessDefault: $authenticator instanceof StubAuthenticator ? AccessDefault::RequireLogin : AccessDefault::Public,
            environment: 'test',
            trustedHosts: ['^localhost$'],
            logger: $this->logger,
            modules: $authenticator instanceof StubAuthenticator ? [SourceModule::class] : [],
            transports: ['async' => 'doctrine://default?auto_setup=1', 'failed' => 'in-memory://'],
            failureTransport: 'failed',
            databaseUrl: 'pdo-sqlite:///' . $this->directory . '/queue.sqlite',
            maintenance: $gate,
            maintenanceCapability: $capability,
        );
    }

    private function ask(StandaloneApp $app, string $path, string $method = 'GET'): Response
    {
        $request = Request::create('https://localhost' . $path, $method);
        $response = $app->handle($request);
        $app->terminate($request, $response);

        return $response;
    }

    /**
     * @param array<string, mixed> $input
     */
    private function console(StandaloneApp $app, array $input): int
    {
        $console = $app->console();
        $console->setAutoExit(false);

        return $console->run(new ArrayInput($input), new BufferedOutput());
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function queued(): array
    {
        return (new PDO('sqlite:' . $this->directory . '/queue.sqlite'))
            ->query('SELECT id, body, headers, delivered_at, available_at FROM messenger_messages ORDER BY id')
            ->fetchAll(PDO::FETCH_ASSOC);
    }

    private function logged(): string
    {
        return var_export($this->logger, true);
    }
}
