<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Privacy\Support;

use Closure;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Middag\Framework\Bus\Command\CommandSerializer;
use Middag\Framework\Bus\Context\Impersonation;
use Middag\Framework\Bus\Context\UserContextStamp;
use Middag\Framework\Bus\Transport\DoctrineStoredMessages;
use Middag\Framework\Bus\Transport\DoctrineTransportFactory;
use Middag\Framework\Privacy\StoredMessagesPlace;
use Middag\Framework\Tests\Privacy\Fixture\GradeMessage;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Stamp\ErrorDetailsStamp;
use Symfony\Component\Messenger\Stamp\StampInterface;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;
use Symfony\Component\Messenger\Transport\TransportInterface;

/**
 * The transports `failed`, `async` and `memory`, the first two in one table.
 *
 * @internal
 */
final class MessageStore
{
    public const string TABLE = 'middag_matrix_messages';

    public readonly Connection $connection;

    /** @var array<string, TransportInterface> */
    private array $transports;

    /**
     * @param array<string, string> $queues the queue of each transport
     */
    public function __construct(?Connection $connection = null, array $queues = ['async' => 'default', 'failed' => 'failed'])
    {
        $this->connection = $connection ?? DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $factory = new DoctrineTransportFactory($this->connection);
        $this->transports = ['memory' => new InMemoryTransport()];

        foreach ($queues as $name => $queue) {
            $this->transports[$name] = $factory->createTransport('doctrine://default?table_name=' . self::TABLE . '&queue_name=' . $queue, ['transport_name' => $name, 'use_notify' => false], new CommandSerializer());
        }
    }

    public function place(?LoggerInterface $logger = null): StoredMessagesPlace
    {
        return new StoredMessagesPlace($this->messages(), logger: $logger);
    }

    public function messages(): DoctrineStoredMessages
    {
        $factories = array_map(static fn (TransportInterface $transport): Closure => static fn (): TransportInterface => $transport, $this->transports);

        return new DoctrineStoredMessages(new ServiceLocator($factories), ['failed']);
    }

    public function transport(string $name): TransportInterface
    {
        return $this->transports[$name];
    }

    /**
     * One more message about the student, and what only it has.
     *
     * @param array<string, mixed> $more
     */
    public function put(int|string|null $student, int|string|null $sender = null, string $transport = 'failed', array $more = [], int|string|null $actor = null, StampInterface ...$stamps): string
    {
        $course = 'course ' . bin2hex(random_bytes(6));
        $stamps[] = new ErrorDetailsStamp('RuntimeException', 0, 'Refused for the colleague Bia');

        if ($sender !== null) {
            $stamps[] = new UserContextStamp($sender, $actor === null ? null : new Impersonation($actor));
        }

        $this->transports[$transport]->send(new Envelope(new GradeMessage($student, $course, $more), $stamps));

        return $course;
    }

    public function lastId(): string
    {
        return (string) $this->connection->fetchOne('SELECT MAX(id) FROM ' . self::TABLE);
    }

    public function count(): int
    {
        return (int) $this->connection->fetchOne('SELECT COUNT(*) FROM ' . self::TABLE);
    }
}
