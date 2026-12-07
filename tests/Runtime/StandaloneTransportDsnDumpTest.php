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
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use stdClass;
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

        $secrets->messengerTransport($factory, 'async', ['transport_name' => 'async'], new PhpSerializer());

        self::assertSame('redis://queue:p%40ss@redis.example.test:6379/messages', $factory->dsn);
        self::assertSame(['transport_name' => 'async'], $factory->options);

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('no DSN for the transport "other"');
        $secrets->messengerTransport($factory, 'other', [], new PhpSerializer());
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

    /**
     * @param array<string, string|TransportOptions> $transports
     */
    private function create(array $transports): StandaloneApp
    {
        $this->releaseSlots();

        return StandaloneApp::create(
            projectDir: self::APP,
            debug: true,
            authenticator: NoAuthenticator::None,
            accessDefault: AccessDefault::Public,
            environment: 'test',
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
     * @return array<string, string> path => contents of every file of the dump
     */
    private function dumpedFiles(): array
    {
        $root = self::APP . '/var/cache/test/container';
        self::assertDirectoryExists($root, 'the container was dumped');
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
