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
use Middag\Framework\Database\Contract\ConnectionAdapterInterface;
use Middag\Framework\Database\Contract\TransactionManagerInterface;
use Middag\Framework\Database\Internal\DbalTransactionConnectionAdapter;
use Middag\Framework\Database\OutsideInTransactionException;
use Middag\Framework\Http\Security\AccessDefault;
use Middag\Framework\Kernel\Container\TestServiceContainerPass;
use Middag\Framework\Kernel\Facade\AbstractFacade;
use Middag\Framework\Persistence\Model;
use Middag\Framework\Runtime\Internal\StandaloneBootstrap;
use Middag\Framework\Runtime\NoAuthenticator;
use Middag\Framework\Runtime\StandaloneApp;
use Middag\Framework\Shared\Util\Environment;
use Middag\Framework\Tests\Bus\Fixture\RecordCommand;
use Middag\Framework\Tests\Fixture\HostQueue\ArrayLogger;
use PDO;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use RuntimeException;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Transport\SetupableTransportInterface;
use Symfony\Component\Messenger\Transport\TransportInterface;
use Symfony\Component\Mime\Email;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * The advice of `docs/worker.md` in the standalone composition: a `doctrine://`
 * message sent inside `ConnectionAdapterInterface::transaction()` belongs to
 * the transaction that writes the fact.
 *
 * @internal
 */
#[CoversClass(DbalTransactionConnectionAdapter::class)]
#[CoversClass(StandaloneBootstrap::class)]
final class StandaloneTransactionTest extends TestCase
{
    private const string APP = __DIR__ . '/../Fixtures/QueueApp';

    private ConnectionAdapterInterface $database;

    private Connection $dbal;

    private TransportInterface $transport;

    private TransactionManagerInterface $manager;

    private CacheInterface $cache;

    private ContainerInterface $container;

    private ArrayLogger $log;

    protected function setUp(): void
    {
        (new Filesystem())->remove(self::APP . '/var');

        $this->log = new ArrayLogger();
        $app = StandaloneApp::create(
            projectDir: self::APP,
            authenticator: NoAuthenticator::None,
            debug: true,
            accessDefault: AccessDefault::Public,
            environment: 'test',
            logger: $this->log,
            transports: ['async' => 'doctrine://default', 'failed' => 'doctrine://default?queue_name=failed'],
            failureTransport: 'failed',
            databaseUrl: 'pdo-sqlite:///:memory:',
        );

        $services = $app->container()->get(TestServiceContainerPass::ID);
        self::assertInstanceOf(ContainerInterface::class, $services);

        $this->container = $app->container();
        $database = $app->container()->get('test.database');
        $dbal = $services->get(Connection::class);
        $transport = $services->get('messenger.transport.async');
        $manager = $app->container()->get('test.transactions');
        self::assertInstanceOf(TransactionManagerInterface::class, $manager);
        $this->manager = $manager;
        $cache = $app->container()->get('test.cache');
        self::assertInstanceOf(CacheInterface::class, $cache);
        $this->cache = $cache;
        self::assertInstanceOf(ConnectionAdapterInterface::class, $database);
        self::assertInstanceOf(Connection::class, $dbal);
        self::assertInstanceOf(TransportInterface::class, $transport);
        self::assertInstanceOf(SetupableTransportInterface::class, $transport);

        $transport->setup();
        $database->execute('CREATE TABLE fact (id INTEGER PRIMARY KEY, name TEXT)');

        $this->database = $database;
        $this->dbal = $dbal;
        $this->transport = $transport;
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
    public function theDefaultManagerSharesTheTransactionOfTheConnection(): void
    {
        $manager = $this->manager;
        $facts = [];
        $count = function () use (&$facts): void {
            $facts[] = \count($this->database->findAll('fact'));
        };

        $this->database->transaction(function (ConnectionAdapterInterface $database) use ($manager, $count, &$facts): void {
            $manager->afterCommit($count);
            $database->insert('fact', ['name' => 'one']);
            $manager->executeAtomic(static fn (): int => $database->insert('fact', ['name' => 'two']));
            self::assertSame([], $facts);
        });

        self::assertSame([2], $facts);
    }

    #[Test]
    public function theLogOfTheApplicationSaysThatTheDataMayHaveBeenSaved(): void
    {
        $own = new RuntimeException('Of the application.');

        try {
            $this->database->transaction(function () use ($own): never {
                $this->dbal->getNativeConnection()->exec('COMMIT');

                throw $own;
            });
            self::fail('transaction() returned as if it had saved.');
        } catch (RuntimeException $runtimeException) {
            self::assertSame($own, $runtimeException);
        }

        self::assertCount(1, array_filter($this->log->messages('error'), static fn (string $line): bool => str_contains($line, 'may have been saved')));
    }

    #[Test]
    public function whatLeavesIsRefusedInsideTheTransactionAndUndoesIt(): void
    {
        $mailer = $this->container->get('test.mailer');
        $client = $this->container->get('test.http');
        self::assertInstanceOf(MailerInterface::class, $mailer);
        self::assertInstanceOf(HttpClientInterface::class, $client);
        $email = (new Email())->from('a@example.org')->to('b@example.org')->text('x');

        foreach ([static fn () => $mailer->send($email), static fn (): ResponseInterface => $client->request('GET', 'https://api.example.org/')] as $leave) {
            foreach ([fn (callable $work): mixed => $this->database->transaction($work), fn (callable $work): mixed => $this->manager->executeAtomic($work)] as $write) {
                try {
                    $write(function () use ($leave): void {
                        $this->database->insert('fact', ['name' => 'undone']);
                        $leave();
                    });
                    self::fail('It left inside the transaction.');
                } catch (OutsideInTransactionException $refused) {
                    self::assertStringContainsString('Do it in afterCommit()', $refused->getMessage());
                }

                self::assertSame([], $this->database->findAll('fact'));
            }
        }

        $sent = 0;
        $this->manager->executeAtomic(function () use ($mailer, $email, &$sent): void {
            $this->manager->afterCommit(static function () use ($mailer, $email, &$sent): void {
                $mailer->send($email);
                ++$sent;
            });
        });
        self::assertSame(1, $sent);

        // One that somebody opened by hand is not of the library, and a call of
        // the library inside it is.
        $this->dbal->beginTransaction();
        $mailer->send($email);

        foreach ([fn (callable $work): mixed => $this->database->transaction($work), fn (callable $work): mixed => $this->manager->executeAtomic($work)] as $write) {
            $write(static function () use ($mailer, $email, $client): void {
                foreach ([static fn () => $mailer->send($email), static fn (): ResponseInterface => $client->request('GET', 'https://api.example.org/')] as $leave) {
                    try {
                        $leave();
                        self::fail('It left inside the call.');
                    } catch (OutsideInTransactionException $refused) {
                        self::assertStringContainsString('afterCommit() would not run: send a message to a queue in the same database', $refused->getMessage());
                    }
                }
            });
        }

        $mailer->send($email);
        $this->dbal->rollBack();
    }

    #[Test]
    public function theCacheStaysOutOfTheTransactionAndIsClearedAfterTheCommit(): void
    {
        $count = fn (): int => (int) $this->dbal->fetchOne('SELECT COUNT(*) FROM fact');
        self::assertSame(0, $this->cache->get('facts', $count));

        try {
            $this->manager->executeAtomic(function () use ($count): never {
                $this->database->insert('fact', ['name' => 'undone']);
                $this->cache->delete('facts');
                self::assertSame(1, $this->cache->get('facts', $count));

                throw new RuntimeException('undone');
            });
        } catch (RuntimeException) {
        }

        self::assertSame(0, $this->cache->get('facts', static fn (): int => 99), 'What was undone changed the cache.');

        $this->database->transaction(function (ConnectionAdapterInterface $database) use ($count): void {
            $database->insert('fact', ['name' => 'saved']);
            $this->cache->delete('facts');
            self::assertSame(1, $this->cache->get('facts', $count));
        });

        self::assertSame(1, $this->cache->get('facts', $count));
        self::assertSame(1, $this->cache->get('facts', static fn (): int => 99));
    }

    #[Test]
    public function theCacheStaysOutOfATransactionOpenedByHandAndClearsAtOnce(): void
    {
        $pdo = $this->dbal->getNativeConnection();
        self::assertInstanceOf(PDO::class, $pdo);

        foreach ([$this->dbal, $pdo] as $connection) {
            $this->cache->delete('facts');
            self::assertSame('old', $this->cache->get('facts', static fn (): string => 'old'));

            $connection->beginTransaction();
            self::assertSame('new', $this->cache->get('facts', static fn (): string => 'new'));
            $connection->rollBack();
            self::assertSame('old', $this->cache->get('facts', static fn (): string => 'again'));

            // Nobody tells the end of this one, so waiting for it would never clear.
            $connection->beginTransaction();
            $this->cache->delete('facts');
            $connection->commit();
            self::assertSame('again', $this->cache->get('facts', static fn (): string => 'again'));
        }
    }

    #[Test]
    public function theFactAndTheMessageCommitTogether(): void
    {
        $id = $this->database->transaction(function (ConnectionAdapterInterface $database): int {
            self::assertSame($this->database, $database);

            return $this->placeOrder($database);
        });

        self::assertSame(1, $id);
        self::assertSame([1, 1], $this->counts());
        self::assertFalse($this->dbal->isTransactionActive());
    }

    #[Test]
    public function theFactAndTheMessageRollBackTogether(): void
    {
        $failure = new RuntimeException('domain failure');

        try {
            $this->database->transaction(function (ConnectionAdapterInterface $database) use ($failure): never {
                $this->placeOrder($database);

                throw $failure;
            });
            self::fail('The failure must reach the caller.');
        } catch (RuntimeException $runtimeException) {
            self::assertSame($failure, $runtimeException);
        }

        self::assertSame([0, 0], $this->counts());
        self::assertFalse($this->dbal->isTransactionActive());
    }

    #[Test]
    public function aNestedTransactionThatFailsUndoesTheFactAndTheMessageOfTheOuterOne(): void
    {
        $failure = new RuntimeException('inner failure');

        $answer = $this->manager->executeGraceful(function () use ($failure): void {
            $this->placeOrder($this->database);

            try {
                $this->database->transaction(function (ConnectionAdapterInterface $database) use ($failure): never {
                    $this->placeOrder($database);

                    throw $failure;
                });
            } catch (RuntimeException) {
            }

            // The queue writes on the same connection, and this one is undone too.
            $this->transport->send(new Envelope(new RecordCommand('after the failure')));
        });

        self::assertSame($failure, $answer);
        self::assertSame([0, 0], $this->counts());
        self::assertFalse($this->dbal->isTransactionActive());

        $this->database->transaction($this->placeOrder(...));
        self::assertSame([1, 1], $this->counts());
    }

    private function placeOrder(ConnectionAdapterInterface $database): int
    {
        $id = $database->insert('fact', ['name' => 'placed']);
        $this->transport->send(new Envelope(new RecordCommand('placed')));

        return $id;
    }

    /**
     * @return array{int, int} the facts and the queued messages
     */
    private function counts(): array
    {
        return [
            (int) $this->dbal->fetchOne('SELECT COUNT(*) FROM fact'),
            (int) $this->dbal->fetchOne('SELECT COUNT(*) FROM messenger_messages'),
        ];
    }
}
