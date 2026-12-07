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

use FilesystemIterator;
use LogicException;
use Middag\Framework\Bus\Command\CommandSerializer;
use Middag\Framework\Bus\DependencyInjection\MessengerAutoconfiguration;
use Middag\Framework\Bus\DependencyInjection\MessengerDefinitions;
use Middag\Framework\Bus\DependencyInjection\TransportOptions;
use Middag\Framework\Http\Security\AccessDefault;
use Middag\Framework\Kernel\Container\TestServiceContainerPass;
use Middag\Framework\Kernel\Facade\AbstractFacade;
use Middag\Framework\Persistence\Model;
use Middag\Framework\Runtime\Internal\StandaloneBootstrap;
use Middag\Framework\Runtime\Internal\StandaloneSecrets;
use Middag\Framework\Runtime\NoAuthenticator;
use Middag\Framework\Runtime\StandaloneApp;
use Middag\Framework\Shared\Util\Environment;
use Middag\Framework\Tests\Bus\Fixture\PlainRoutedMessage;
use Middag\Framework\Tests\Bus\Fixture\ScheduledTaskFixture;
use Middag\Framework\Tests\Runtime\Fixture\Guarantees\TamperingModule;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use stdClass;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;
use Symfony\Component\Messenger\Transport\Serialization\PhpSerializer;
use Symfony\Component\Messenger\Transport\Serialization\SerializerInterface;
use Symfony\Component\Messenger\Transport\TransportFactoryInterface;
use Symfony\Component\Messenger\Transport\TransportInterface;

/**
 * The dumped container of the standalone composition holds no Messenger
 * transport DSN (FW-025): a DSN given as a string or in a TransportOptions
 * reaches the transport from the synthetic secrets service on every boot. A
 * DSN that references an environment variable stays a definition argument,
 * and the dump holds only the reference.
 *
 * @internal
 */
#[CoversClass(StandaloneApp::class)]
#[CoversClass(StandaloneSecrets::class)]
#[CoversClass(StandaloneBootstrap::class)]
final class StandaloneTransportDsnDumpTest extends TestCase
{
    private const string APP = __DIR__ . '/../Fixtures/App';

    private const string ENV = 'MIDDAG_TEST_QUEUE_DSN';

    protected function setUp(): void
    {
        (new Filesystem())->remove(self::APP . '/var');
    }

    protected function tearDown(): void
    {
        unset($_ENV[self::ENV], $_SERVER[self::ENV]);
        putenv(self::ENV);
        TamperingModule::$tamper = null;
        (new Filesystem())->remove(self::APP . '/var');
        Environment::reset();
        $this->releaseSlots();
    }

    #[Test]
    public function aTransportDsnWithACredentialIsNotWrittenIntoTheDump(): void
    {
        $app = $this->create([
            'async' => 'in-memory://queue:async-secret-7d1@queue.example.test',
            'tuned' => new TransportOptions('in-memory://queue:tuned-secret-2b8@tuned.example.test', retryStrategy: ['max_retries' => 5]),
            'failed' => 'in-memory://',
        ]);

        $this->assertRoundTrip($app, 'async');
        $this->assertRoundTrip($app, 'tuned');
        $this->assertDumpHoldsNone(['async-secret-7d1', 'tuned-secret-2b8', 'queue.example.test', 'tuned.example.test']);
    }

    #[Test]
    public function theDumpedContainerBuildsTheTransportsFromTheDsnsOfTheBoot(): void
    {
        $transports = ['async' => 'in-memory://queue:async-secret-7d1@queue.example.test', 'failed' => 'in-memory://'];
        $this->create($transports);
        $this->releaseSlots();

        // The second boot loads the dumped file: the transport still works.
        $this->assertRoundTrip($this->create($transports), 'async');
        $this->assertDumpHoldsNone(['async-secret-7d1']);
    }

    #[Test]
    public function aPercentEscapedAsInTheContainerIsReadAsOnePercent(): void
    {
        // As in a definition argument, a percent sign of the DSN is written `%%`.
        $app = $this->create(['async' => 'in-memory://queue:p%%40ss%%21word@queue.example.test', 'failed' => 'in-memory://']);

        $this->assertRoundTrip($app, 'async');
        $this->assertDumpHoldsNone(['40ss', '21word']);
    }

    #[Test]
    public function theSecretsGiveTheFactoryTheDsnOfTheBootWithEscapedPercentsRead(): void
    {
        $factory = new class implements TransportFactoryInterface {
            public ?string $dsn = null;

            /** @var array<mixed> */
            public array $options = [];

            public function createTransport(string $dsn, array $options, SerializerInterface $serializer): TransportInterface
            {
                $this->dsn = $dsn;
                $this->options = $options;

                return new InMemoryTransport();
            }

            public function supports(string $dsn, array $options): bool
            {
                return true;
            }
        };
        $secrets = new StandaloneSecrets(null, 'null://null', ['async' => 'redis://queue:p%%40ss@redis.example.test:6379/messages']);

        $secrets->messengerTransport('async', ['transport_name' => 'async'], new PhpSerializer(), $factory);

        self::assertSame('redis://queue:p%40ss@redis.example.test:6379/messages', $factory->dsn);
        self::assertSame(['transport_name' => 'async'], $factory->options);

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('no DSN for the transport "other"');
        $secrets->messengerTransport('other', [], new PhpSerializer(), $factory);
    }

    #[Test]
    public function anEnvironmentDsnStaysAReferenceThatTheContainerResolves(): void
    {
        $_ENV[self::ENV] = $_SERVER[self::ENV] = 'in-memory://queue:env-secret-5c4@env.example.test';

        // A literal DSN after the reference still leaves the dump.
        $app = $this->create(['async' => '%env(' . self::ENV . ')%', 'later' => 'in-memory://queue:later-secret-9e0@later.example.test', 'failed' => 'in-memory://']);

        $this->assertRoundTrip($app, 'async');
        $this->assertRoundTrip($app, 'later');
        $this->assertDumpHoldsNone(['env-secret-5c4', 'env.example.test', 'later-secret-9e0']);
        $this->assertDumpHolds(self::ENV);
    }

    #[Test]
    public function aPercentEncodedCharacterEscapedAsInTheContainerIsNotTakenForAReference(): void
    {
        // "senhaça", percent-encoded and escaped: `%%C3%%A7` is no `%name%`.
        $app = $this->create(['async' => 'in-memory://queue:senha%%C3%%A7a-4f2@queue.example.test', 'failed' => 'in-memory://']);

        $this->assertRoundTrip($app, 'async');
        $this->assertDumpHoldsNone(['senha', 'C3%A7', 'C3%%A7', 'a-4f2']);
    }

    #[Test]
    public function aParameterDsnStaysAReferenceThatTheContainerResolves(): void
    {
        // A parameter name with a hyphen, as the container's grammar allows.
        TamperingModule::$tamper = static function (ContainerBuilder $container): void {
            $container->setParameter('queue-dsn', 'in-memory://queue:param-secret-1a3@param.example.test');
        };

        $app = $this->create(['async' => '%queue-dsn%', 'failed' => 'in-memory://'], [TamperingModule::class]);

        $this->assertRoundTrip($app, 'async');
        $this->assertDumpHolds('queue-dsn');
    }

    #[Test]
    public function aLiteralSchemeFollowedByOneReferenceIsAccepted(): void
    {
        $_ENV[self::ENV] = $_SERVER[self::ENV] = 'queue:scheme-secret-8d5@scheme.example.test';

        $app = $this->create(['async' => 'in-memory://%env(' . self::ENV . ')%', 'failed' => 'in-memory://']);

        $this->assertRoundTrip($app, 'async');
        $this->assertDumpHoldsNone(['scheme-secret-8d5']);
    }

    #[Test]
    #[DataProvider('mixedDsns')]
    public function aReferenceBesideOtherLiteralTextIsRefusedNamingOnlyTheScheme(string $dsn): void
    {
        try {
            $this->create(['async' => $dsn, 'failed' => 'in-memory://']);
            self::fail('a DSN with literal text beside a reference is refused');
        } catch (LogicException $logicException) {
            self::assertStringContainsString('The DSN of the transport "async"', $logicException->getMessage());
            self::assertStringNotContainsString('mixed-secret-6e1', $logicException->getMessage());
            self::assertStringNotContainsString(self::ENV, $logicException->getMessage());
            self::assertStringContainsString('as `%%`', $logicException->getMessage(), 'the message says how to write a literal percent sign');
        }

        self::assertDirectoryDoesNotExist(self::APP . '/var/cache/test/container', 'nothing was dumped');
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function mixedDsns(): iterable
    {
        yield 'a literal user and password before an environment host' => ['redis://u:mixed-secret-6e1@%env(' . self::ENV . ')%'];

        yield 'a literal host after an environment user' => ['redis://%env(' . self::ENV . ')%@mixed-secret-6e1.example.test'];

        yield 'two references' => ['redis://%env(' . self::ENV . ')%:%env(' . self::ENV . ')%'];

        yield 'a literal query after a parameter' => ['%queue_dsn%?mixed-secret-6e1=1'];

        yield 'an unescaped percent-encoding the container reads as a reference' => ['in-memory://u:p%40ssmixed-secret-6e1%%21@queue.example.test'];
    }

    #[Test]
    #[DataProvider('refusedDsnsAndTheirScheme')]
    public function theRefusalNamesTheSchemeOnlyWhenItIsFollowedByTwoSlashes(string $dsn, string $named): void
    {
        try {
            $this->create(['async' => $dsn, 'failed' => 'in-memory://']);
            self::fail('a DSN with literal text beside a reference is refused');
        } catch (LogicException $logicException) {
            self::assertStringContainsString('"async" (' . $named . ')', $logicException->getMessage());
            self::assertStringNotContainsString('secretuser', $logicException->getMessage());
        }
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function refusedDsnsAndTheirScheme(): iterable
    {
        yield 'a scheme' => ['redis://u:mixed-secret-6e1@%env(' . self::ENV . ')%', 'scheme "redis"'];

        yield 'a user and no scheme' => ['secretuser:mixed-secret-6e1@%env(' . self::ENV . ')%', 'no scheme'];

        yield 'a scheme without slashes' => ['secretuser:%env(' . self::ENV . ')%', 'no scheme'];
    }

    #[Test]
    public function aMessageThatIsNotACommandRoutedToALiteralDsnTransportFailsTheCompile(): void
    {
        // FW-008 reads the serializer of the transport definition: the
        // rewritten definition keeps it where the check reads it.
        TamperingModule::$tamper = static function (ContainerBuilder $container): void {
            // The tags `#[AsMessage('async')]` gives the class (FW-008).
            $container->register('test.plain_routed_message', PlainRoutedMessage::class)
                ->addTag('container.excluded', ['source' => "because it's a messenger message"])
                ->addTag(MessengerAutoconfiguration::MESSAGE_TAG, ['transports' => ['async']]);
        };

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('The message "' . PlainRoutedMessage::class . '" is routed to the transport "async", whose serializer is ' . CommandSerializer::class);

        $this->create(['async' => 'in-memory://queue:async-secret-7d1@queue.example.test', 'failed' => 'in-memory://'], [TamperingModule::class]);
    }

    #[Test]
    public function aSchedulerTaskNamingALiteralDsnTransportFailsTheCompile(): void
    {
        TamperingModule::$tamper = static function (ContainerBuilder $container): void {
            // The tag `#[AsCronTask('0 3 * * *', transports: 'async')]` gives a service.
            $container->register('test.scheduled_task', ScheduledTaskFixture::class)
                ->addTag('scheduler.task', ['trigger' => 'cron', 'expression' => '0 3 * * *', 'schedule' => 'default', 'transports' => 'async']);
        };

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('names the transport "async", whose serializer is ' . CommandSerializer::class);

        $this->create(['async' => 'in-memory://queue:async-secret-7d1@queue.example.test', 'failed' => 'in-memory://'], [TamperingModule::class]);
    }

    /**
     * @param array<string, string|TransportOptions> $transports
     * @param list<class-string>                     $modules
     */
    private function create(array $transports, array $modules = []): StandaloneApp
    {
        $this->releaseSlots();

        return StandaloneApp::create(
            projectDir: self::APP,
            debug: true,
            authenticator: NoAuthenticator::None,
            accessDefault: AccessDefault::Public,
            environment: 'test',
            modules: $modules,
            transports: $transports,
            failureTransport: 'failed',
        );
    }

    private function assertRoundTrip(StandaloneApp $app, string $name): void
    {
        $locator = $app->container()->get(TestServiceContainerPass::ID);
        self::assertInstanceOf(ContainerInterface::class, $locator);
        $receivers = $locator->get(MessengerDefinitions::RECEIVER_LOCATOR);
        self::assertInstanceOf(ContainerInterface::class, $receivers);
        $transport = $receivers->get($name);
        self::assertInstanceOf(TransportInterface::class, $transport);

        $message = new stdClass();
        $transport->send(new Envelope($message));
        $received = [...$transport->get()];

        self::assertCount(1, $received, sprintf('the transport "%s" delivers what it was sent', $name));
        self::assertSame($message, $received[0]->getMessage());
    }

    /**
     * @param list<string> $needles
     */
    private function assertDumpHoldsNone(array $needles): void
    {
        foreach ($this->dumpedFiles() as $path => $contents) {
            foreach ($needles as $needle) {
                self::assertStringNotContainsString($needle, $contents, sprintf('%s holds "%s"', basename($path), $needle));
            }
        }
    }

    private function assertDumpHolds(string $needle): void
    {
        self::assertNotSame([], array_filter($this->dumpedFiles(), static fn (string $contents): bool => str_contains($contents, $needle)));
    }

    /**
     * @return array<string, string> path => contents of every file the application wrote under var/
     */
    private function dumpedFiles(): array
    {
        self::assertDirectoryExists(self::APP . '/var/cache/test/container', 'the container was dumped');
        $root = self::APP . '/var';
        $files = [];

        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS)) as $file) {
            \assert($file instanceof SplFileInfo);
            $files[$file->getPathname()] = (string) file_get_contents($file->getPathname());
        }

        self::assertNotSame([], $files);

        return $files;
    }

    private function releaseSlots(): void
    {
        AbstractFacade::clearResolvedInstances();
        AbstractFacade::setFacadeContainer(null);
        Model::unsetEventDispatcher();
    }
}
