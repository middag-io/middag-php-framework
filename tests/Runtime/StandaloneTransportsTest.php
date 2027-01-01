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

use InvalidArgumentException;
use Middag\Framework\Bus\Command\CommandSerializer;
use Middag\Framework\Bus\Console\ConsumeMessagesCommand;
use Middag\Framework\Bus\Console\RunRecurringCommand;
use Middag\Framework\Bus\DependencyInjection\MessengerDefinitions;
use Middag\Framework\Bus\DependencyInjection\TransportOptions;
use Middag\Framework\Http\Security\AccessDefault;
use Middag\Framework\Kernel\Container\TestServiceContainerPass;
use Middag\Framework\Kernel\Facade\AbstractFacade;
use Middag\Framework\Persistence\Model;
use Middag\Framework\Runtime\NoAuthenticator;
use Middag\Framework\Runtime\StandaloneApp;
use Middag\Framework\Shared\Util\Environment;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\AbstractLogger;
use stdClass;
use Stringable;
use Symfony\Component\Console\Command\LazyCommand;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Retry\RetryStrategyInterface;
use Symfony\Component\Messenger\Stamp\RedeliveryStamp;

/**
 * The queue options of the composition fail early, naming the option.
 *
 * @internal
 */
#[CoversClass(StandaloneApp::class)]
final class StandaloneTransportsTest extends TestCase
{
    protected function tearDown(): void
    {
        // create() reports the environment as the host hint; leave none behind.
        Environment::reset();
        Request::setTrustedHosts([]);
        AbstractFacade::clearResolvedInstances();
        AbstractFacade::setFacadeContainer(null);
        Model::unsetEventDispatcher();
    }

    /**
     * @param array<string, string|TransportOptions> $transports
     */
    #[Test]
    #[DataProvider('refusedOptions')]
    public function aRefusedQueueOptionFailsEarly(string $environment, array $transports, ?string $failure, ?string $database, string $message): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($message);

        StandaloneApp::create(
            projectDir: __DIR__ . '/../Fixtures/App',
            authenticator: NoAuthenticator::None,
            debug: 'prod' !== $environment,
            accessDefault: AccessDefault::Public,
            environment: $environment,
            trustedHosts: ['^localhost$'],
            transports: $transports,
            failureTransport: $failure,
            databaseUrl: $database,
        );
    }

    /**
     * @return iterable<string, array{0: string, 1: array<string, string|TransportOptions>, 2: null|string, 3: null|string, 4: string}>
     */
    public static function refusedOptions(): iterable
    {
        yield 'durable without a failure transport' => ['test', ['async' => 'doctrine://default'], null, 'sqlite:///:memory:', '"failureTransport" option is required'];

        yield 'failure transport that is not a transport' => ['test', ['async' => 'in-memory://'], 'failed', null, '"failureTransport" option "failed" is not a key'];

        yield 'in-memory in prod' => ['prod', ['async' => 'in-memory://'], null, null, 'loses every message in prod'];

        yield 'doctrine without a database' => ['test', ['async' => 'doctrine://default', 'failed' => 'doctrine://default?queue_name=failed'], 'failed', null, 'needs the "databaseUrl" option'];

        yield 'options in prod with in-memory' => ['prod', ['async' => new TransportOptions('in-memory://')], null, null, 'loses every message in prod'];

        yield 'options naming a missing failure transport' => ['test', ['async' => new TransportOptions('in-memory://', failureTransport: 'gone')], null, null, 'The failure transport "gone" of the "transports" option "async"'];

        yield 'in-memory serializing under the command serializer' => ['test', ['async' => 'in-memory://?serialize=true'], null, null, 'The "transports" option "async" uses in-memory:// with serialize'];

        // Symfony reads the flag with FILTER_VALIDATE_BOOL, so every spelling
        // that turns the round-trip on is refused, not just "true".
        yield 'in-memory serializing, written as 1' => ['test', ['async' => 'in-memory://?serialize=1'], null, null, 'uses in-memory:// with serialize'];

        yield 'in-memory serializing, written as on' => ['test', ['async' => 'in-memory://?serialize=on'], null, null, 'uses in-memory:// with serialize'];

        yield 'options with in-memory serializing' => ['test', ['async' => new TransportOptions('in-memory://?serialize=true')], null, null, 'uses in-memory:// with serialize'];

        yield 'in-memory serializing, naming the command serializer' => ['test', ['async' => new TransportOptions('in-memory://?serialize=true', serializer: CommandSerializer::class)], null, null, 'uses in-memory:// with serialize'];

        yield 'sync as the failure transport in prod' => ['prod', ['async' => 'doctrine://default', 'failed' => 'sync://'], 'failed', 'sqlite:///:memory:', 'The failure transport "failed" of the "transports" option "async" uses sync://'];

        yield 'sync as the failure transport of one transport in prod' => ['prod', ['async' => new TransportOptions('doctrine://default', failureTransport: 'now'), 'now' => 'sync://', 'failed' => 'doctrine://default?queue_name=failed'], 'failed', 'sqlite:///:memory:', 'The failure transport "now" of the "transports" option "async" uses sync://'];
    }

    /**
     * The refusal is about the command serializer losing the stamp the
     * in-memory ack needs, so everything that does not hit that case still
     * compiles.
     *
     * @param array<string, string|TransportOptions> $transports
     */
    #[Test]
    #[DataProvider('acceptedInMemoryOptions')]
    public function anInMemoryTransportThatKeepsItsAckCompiles(array $transports): void
    {
        $app = StandaloneApp::create(
            projectDir: __DIR__ . '/../Fixtures/App',
            authenticator: NoAuthenticator::None,
            debug: true,
            accessDefault: AccessDefault::Public,
            environment: 'test',
            transports: $transports + ['failed' => 'in-memory://'],
            failureTransport: 'failed',
        );

        self::assertInstanceOf(StandaloneApp::class, $app);
    }

    /**
     * @return iterable<string, array{array<string, string|TransportOptions>}>
     */
    public static function acceptedInMemoryOptions(): iterable
    {
        yield 'in-memory without serialize' => [['async' => 'in-memory://']];

        yield 'in-memory with serialize off' => [['async' => 'in-memory://?serialize=false']];

        yield 'sync' => [['async' => 'sync://']];

        yield 'options with in-memory without serialize' => [['async' => new TransportOptions('in-memory://')]];
    }

    /**
     * The refusal is about a queue in production whose failures nothing keeps.
     *
     * @param array<string, string|TransportOptions> $transports
     */
    #[Test]
    #[DataProvider('acceptedSyncFailureTransports')]
    public function aSyncFailureTransportThatNoQueueUsesInProdCompiles(string $environment, array $transports): void
    {
        $app = StandaloneApp::create(
            projectDir: __DIR__ . '/../Fixtures/App',
            authenticator: NoAuthenticator::None,
            debug: 'prod' !== $environment,
            accessDefault: AccessDefault::Public,
            environment: $environment,
            trustedHosts: ['^localhost$'],
            transports: $transports,
            failureTransport: 'failed',
            databaseUrl: 'sqlite:///:memory:',
        );

        self::assertInstanceOf(StandaloneApp::class, $app);
    }

    /**
     * @return iterable<string, array{string, array<string, string|TransportOptions>}>
     */
    public static function acceptedSyncFailureTransports(): iterable
    {
        yield 'outside prod' => ['test', ['async' => 'doctrine://default', 'failed' => 'sync://']];

        yield 'in prod, with no queue' => ['prod', ['async' => 'sync://', 'failed' => 'sync://']];

        yield 'in prod, with a failure transport of its own' => ['prod', [
            'async' => new TransportOptions('doctrine://default', failureTransport: 'kept'),
            'kept' => new TransportOptions('doctrine://default?queue_name=kept', failureTransport: 'kept'),
            'failed' => 'sync://',
        ]];
    }

    /**
     * @param array<string, string|TransportOptions> $transports
     * @param list<array<string, string>>            $expected
     */
    #[Test]
    #[DataProvider('placesForFailures')]
    public function outsideProdAPlaceForFailuresThatKeepsNothingIsToldOnce(array $transports, array $expected): void
    {
        $told = [];
        $logger = new class($told) extends AbstractLogger {
            /** @param list<array<string, string>> $told */
            public function __construct(private array &$told) {}

            public function log($level, string|Stringable $message, array $context = []): void
            {
                if (isset($context['failure'])) {
                    $this->told[] = ['queue' => $context['queue'] ?? '', 'failure' => $context['failure']];
                }
            }
        };
        $app = StandaloneApp::create(
            projectDir: __DIR__ . '/../Fixtures/App',
            authenticator: NoAuthenticator::None,
            debug: true,
            accessDefault: AccessDefault::Public,
            environment: 'test',
            logger: $logger,
            transports: $transports,
            failureTransport: 'failed',
            databaseUrl: 'sqlite:///:memory:',
        );
        self::assertSame([], $told, 'a request says nothing');

        $app->console();
        $app->console();

        self::assertSame($expected, $told);
    }

    /**
     * @return iterable<string, array{array<string, string|TransportOptions>, list<array<string, string>>}>
     */
    public static function placesForFailures(): iterable
    {
        yield 'sync' => [['async' => 'doctrine://default', 'failed' => 'sync://'], [['queue' => 'async', 'failure' => 'failed']]];

        yield 'in memory' => [['async' => 'doctrine://default', 'failed' => 'in-memory://'], [['queue' => 'async', 'failure' => 'failed']]];

        yield 'one that keeps them' => [['async' => 'doctrine://default', 'failed' => 'doctrine://default?queue_name=failed'], []];

        yield 'a queue that keeps nothing either' => [['async' => 'in-memory://', 'failed' => 'in-memory://'], []];
    }

    #[Test]
    public function aTransportGivenWithOptionsKeepsItsRetryStrategy(): void
    {
        $app = StandaloneApp::create(
            projectDir: __DIR__ . '/../Fixtures/App',
            authenticator: NoAuthenticator::None,
            debug: true,
            accessDefault: AccessDefault::Public,
            environment: 'test',
            transports: [
                'async' => new TransportOptions('in-memory://', retryStrategy: ['max_retries' => 7]),
                'plain' => 'in-memory://',
                'failed' => 'in-memory://',
            ],
            failureTransport: 'failed',
        );

        $locator = $app->container()->get(TestServiceContainerPass::ID);
        self::assertInstanceOf(ContainerInterface::class, $locator);
        $strategies = $locator->get(MessengerDefinitions::RETRY_STRATEGY_LOCATOR);
        self::assertInstanceOf(ContainerInterface::class, $strategies);

        $fifthRetry = new Envelope(new stdClass(), [new RedeliveryStamp(5)]);
        $async = $strategies->get('async');
        $plain = $strategies->get('plain');
        self::assertInstanceOf(RetryStrategyInterface::class, $async);
        self::assertInstanceOf(RetryStrategyInterface::class, $plain);
        self::assertTrue($async->isRetryable($fifthRetry), 'max_retries 7 from the options');
        self::assertFalse($plain->isRetryable($fifthRetry), 'a bare DSN keeps the default of 3');
    }

    #[Test]
    public function theConsoleHasTheDrainingConsumeAndTheRecurringRun(): void
    {
        $app = StandaloneApp::create(
            projectDir: __DIR__ . '/../Fixtures/App',
            authenticator: NoAuthenticator::None,
            debug: true,
            accessDefault: AccessDefault::Public,
            environment: 'test',
        );
        $console = $app->console();

        self::assertTrue($console->has(RunRecurringCommand::NAME));
        $consume = $console->find('messenger:consume');
        $consume = $consume instanceof LazyCommand ? $consume->getCommand() : $consume;
        self::assertInstanceOf(ConsumeMessagesCommand::class, $consume);
        self::assertTrue($consume->getDefinition()->hasOption(ConsumeMessagesCommand::STOP_WHEN_EMPTY));
    }

    #[Test]
    public function theRecurringRunNamesItsCommandThroughTheConsoleApplication(): void
    {
        $app = StandaloneApp::create(
            projectDir: __DIR__ . '/../Fixtures/App',
            authenticator: NoAuthenticator::None,
            debug: true,
            accessDefault: AccessDefault::Public,
            environment: 'test',
        );
        $console = $app->console();
        $console->setAutoExit(false);

        $output = new BufferedOutput();

        $status = $console->run(new ArrayInput(['command' => RunRecurringCommand::NAME, RunRecurringCommand::ARGUMENT => 'Missing']), $output);

        self::assertSame(2, $status);
        self::assertStringContainsString('No recurring command "Missing"', $output->fetch());
    }
}
