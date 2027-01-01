<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Runtime;

use Middag\Framework\Bus\Context\UserContextStamp;
use Middag\Framework\Http\Security\AccessDefault;
use Middag\Framework\Kernel\Container\TestServiceContainerPass;
use Middag\Framework\Kernel\Facade\AbstractFacade;
use Middag\Framework\Logging\LogTrace;
use Middag\Framework\Logging\Redactor\DefaultSecretRedactor;
use Middag\Framework\Logging\Redactor\ThrowableTextRedactor;
use Middag\Framework\Observability\ErrorReports;
use Middag\Framework\Observability\SentryErrorReporter;
use Middag\Framework\Persistence\Model;
use Middag\Framework\Runtime\NoAuthenticator;
use Middag\Framework\Runtime\StandaloneApp;
use Middag\Framework\Shared\Util\Environment;
use Middag\Framework\Tests\Fixtures\App\ConsoleEvents\ConsoleEventsModule;
use Middag\Framework\Tests\Fixtures\App\ConsoleEvents\FailingConsoleCommand;
use Middag\Framework\Tests\Fixtures\App\ErrorReports\RecordingReporter;
use Middag\Framework\Tests\Fixtures\App\ErrorReports\ReportingModule;
use Middag\Framework\Tests\Fixtures\App\SentryReports\SentryModule;
use Middag\Framework\Tests\Fixtures\MaintenanceApp\src\Note;
use Middag\Framework\Tests\Fixtures\MaintenanceApp\src\NoteHandler;
use Middag\Framework\Tests\Observability\Support\SentryClient;
use Monolog\Handler\TestHandler;
use Monolog\Logger;
use Monolog\LogRecord;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\NullLogger;
use RuntimeException;
use Sentry\ClientBuilder;
use Symfony\Component\Console\Event\ConsoleErrorEvent;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\NullOutput;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\Exception\UnrecoverableMessageHandlingException;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * @internal
 */
#[CoversClass(ErrorReports::class)]
#[CoversClass(SentryErrorReporter::class)]
final class StandaloneErrorReportsTest extends TestCase
{
    private TestHandler $lines;

    protected function setUp(): void
    {
        $this->lines = new TestHandler();
        $this->clean();
    }

    protected function tearDown(): void
    {
        NoteHandler::$while = null;
        $this->clean();
    }

    #[Test]
    public function anAnswerOf500IsReportedOnceWithoutItsSecret(): void
    {
        $app = $this->app([ReportingModule::class]);
        $request = Request::create('http://localhost/boom');
        $response = $app->handle($request);
        self::assertSame([], RecordingReporter::$reports, 'the person does not wait for the tool');
        $app->terminate($request, $response);
        $app->terminate($request, $response);

        self::assertSame([[RuntimeException::class, 'connect failed: password=[REDACTED]', ['error' => [
            'code' => 'server_error',
            'requestId' => $response->headers->get('X-Request-Id'),
            'version' => '1.4.0',
            'environment' => 'test',
        ]]]], RecordingReporter::$reports);
    }

    #[Test]
    public function aPageThatDoesNotExistIsNotReported(): void
    {
        $app = $this->app([ReportingModule::class]);
        $request = Request::create('http://localhost/nowhere');
        $response = $app->handle($request);
        $app->terminate($request, $response);

        self::assertSame(404, $response->getStatusCode());
        self::assertSame([], RecordingReporter::$reports);
    }

    #[Test]
    public function aCommandThatFailsIsReportedAndAWrongCallIsNot(): void
    {
        $console = $this->app([ConsoleEventsModule::class, ReportingModule::class])->console();
        $console->setAutoExit(false);
        $console->run(new ArrayInput(['command' => 'no:command']), new NullOutput());
        self::assertSame([], RecordingReporter::$reports);

        $console->run(new ArrayInput(['command' => FailingConsoleCommand::NAME]), new NullOutput());
        self::assertCount(1, RecordingReporter::$reports);
        self::assertSame(FailingConsoleCommand::MESSAGE, RecordingReporter::$reports[0][1]);
        self::assertSame('command_failed', RecordingReporter::$reports[0][2]['error']['code']);
    }

    #[Test]
    public function aWorkIsReportedOnlyWhenItIsNotTriedAgain(): void
    {
        $app = $this->app([ReportingModule::class], 'MaintenanceApp');
        $services = $app->container()->get(TestServiceContainerPass::ID);
        self::assertInstanceOf(ContainerInterface::class, $services);
        $bus = $services->get(MessageBusInterface::class);
        self::assertInstanceOf(MessageBusInterface::class, $bus);
        $console = $app->console();
        $console->setAutoExit(false);
        $consume = ['command' => 'messenger:consume', 'receivers' => ['async'], '--stop-when-empty' => true];

        NoteHandler::$while = static fn (): never => throw new RuntimeException('busy');
        $bus->dispatch(new Note(1), [new UserContextStamp(null)]);
        $console->run(new ArrayInput($consume), new NullOutput());
        self::assertSame([1], NoteHandler::$handled);
        self::assertSame([], RecordingReporter::$reports, 'it is tried again');

        NoteHandler::$while = static fn (): never => throw new UnrecoverableMessageHandlingException('refused');
        $bus->dispatch(new Note(2), [new UserContextStamp(null)]);
        $console->run(new ArrayInput($consume), new NullOutput());
        self::assertSame([1, 2], NoteHandler::$handled);
        self::assertCount(1, RecordingReporter::$reports);
        self::assertSame([UnrecoverableMessageHandlingException::class, 'refused'], \array_slice(RecordingReporter::$reports[0], 0, 2));
        self::assertSame('work_failed', RecordingReporter::$reports[0][2]['error']['code']);
    }

    /** By hand, `middag:recurring:run` ends with the error of the bus around the cause. */
    #[Test]
    public function oneFailureIsTheSameByHandAndByTheSchedule(): void
    {
        $services = $this->app([ReportingModule::class], 'MaintenanceApp')->container()->get(TestServiceContainerPass::ID);
        self::assertInstanceOf(ContainerInterface::class, $services);
        $trace = $services->get(LogTrace::class);
        self::assertInstanceOf(LogTrace::class, $trace);
        $reports = new ErrorReports(static fn (): RecordingReporter => new RecordingReporter(), $trace, new ThrowableTextRedactor(new DefaultSecretRedactor()), new NullLogger());
        $failure = new HandlerFailedException(new Envelope(new Note(1)), [new RuntimeException('busy')]);

        $reports->ofWorkWithNoWorker($failure);
        $reports->ofCommand(new ConsoleErrorEvent(new ArrayInput([]), new NullOutput(), $failure));

        self::assertSame(
            [[RuntimeException::class, 'busy', 'work_failed'], [RuntimeException::class, 'busy', 'command_failed']],
            array_map(static fn (array $report): array => [$report[0], $report[1], $report[2]['error']['code']], RecordingReporter::$reports),
        );
    }

    #[Test]
    public function aReporterThatFailsCostsOneLine(): void
    {
        RecordingReporter::$fails = true;
        $app = $this->app([ReportingModule::class]);
        $request = Request::create('http://localhost/boom');
        $response = $app->handle($request);
        $app->terminate($request, $response);

        self::assertSame(500, $response->getStatusCode());
        self::assertCount(1, $this->said('the reporter failed'));
    }

    #[Test]
    public function theStartWarnsOnceOfAToolWithNoDestination(): void
    {
        foreach ([[null, 1], ['https://public@sentry.invalid/1', 0]] as [$dsn, $expected]) {
            SentryClient::during(ClientBuilder::create(['dsn' => $dsn, 'default_integrations' => false])->getClient(), function () use ($expected): void {
                $this->clean();
                $this->lines->clear();
                $this->app([SentryModule::class])->console();
                self::assertCount($expected, $this->said('The error reports go nowhere'));
            });
        }

        $this->clean();
        $this->app([])->console();
        self::assertCount(0, $this->said('The error reports go nowhere'), 'with no tool there is nothing to say');
    }

    /**
     * @return list<LogRecord>
     */
    private function said(string $text): array
    {
        return array_values(array_filter($this->lines->getRecords(), static fn (LogRecord $line): bool => str_contains($line->message, $text)));
    }

    /**
     * @param list<class-string> $modules
     */
    private function app(array $modules, string $fixture = 'App'): StandaloneApp
    {
        return StandaloneApp::create(
            projectDir: __DIR__ . '/../Fixtures/' . $fixture,
            authenticator: NoAuthenticator::None,
            debug: false,
            accessDefault: AccessDefault::Public,
            environment: 'test',
            trustedHosts: ['^localhost$'],
            logger: new Logger('app', [$this->lines]),
            modules: $modules,
            transports: $fixture === 'App' ? [] : ['async' => 'in-memory://', 'failed' => 'in-memory://'],
            failureTransport: $fixture === 'App' ? null : 'failed',
            version: '1.4.0',
        );
    }

    private function clean(): void
    {
        RecordingReporter::$reports = [];
        RecordingReporter::$fails = false;
        NoteHandler::$handled = [];
        AbstractFacade::clearResolvedInstances();
        AbstractFacade::setFacadeContainer(null);
        Model::unsetEventDispatcher();
        Environment::reset();
        Request::setTrustedHosts([]);
        (new Filesystem())->remove([__DIR__ . '/../Fixtures/App/var/cache/test/container', __DIR__ . '/../Fixtures/MaintenanceApp/var']);
    }
}
