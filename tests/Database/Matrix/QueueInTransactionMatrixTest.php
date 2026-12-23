<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Database\Matrix;

use Doctrine\DBAL\Connection;
use Middag\Framework\Bus\Command\CommandSerializer;
use Middag\Framework\Bus\Transport\DoctrineTransportFactory;
use Middag\Framework\Database\Contract\ConnectionAdapterInterface;
use Middag\Framework\Database\Internal\DbalTransactionConnectionAdapter;
use Middag\Framework\Tests\Bus\Fixture\RecordCommand;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Messenger\Bridge\Doctrine\Transport\DoctrineTransport;
use Symfony\Component\Messenger\Envelope;

/**
 * A `doctrine://` message sent inside `transaction()` of the standalone
 * connection, on a real server (the db-matrix CI job); skipped without
 * MIDDAG_TEST_DSN.
 *
 * @internal
 */
#[CoversClass(DbalTransactionConnectionAdapter::class)]
final class QueueInTransactionMatrixTest extends TestCase
{
    private Connection $dbal;

    private DoctrineTransport $transport;

    protected function setUp(): void
    {
        $this->dbal = MatrixConnection::dbal();
        $this->dropTables();
        $this->dbal->executeStatement('CREATE TABLE middag_fact (name VARCHAR(50) NOT NULL)');

        $transport = (new DoctrineTransportFactory($this->dbal))->createTransport('doctrine://default?table_name=middag_fact_queue', [], new CommandSerializer());
        self::assertInstanceOf(DoctrineTransport::class, $transport);
        $transport->setup();
        $this->transport = $transport;
    }

    protected function tearDown(): void
    {
        if (isset($this->dbal)) {
            $this->dropTables();
            $this->dbal->close();
        }
    }

    #[Test]
    public function theFactAndTheMessageCommitTogether(): void
    {
        $this->placeOrder(fail: false);

        self::assertSame([1, 1], $this->counts());
        self::assertCount(1, [...$this->transport->get()]);
    }

    #[Test]
    public function theFactAndTheMessageRollBackTogether(): void
    {
        try {
            $this->placeOrder(fail: true);
            self::fail('The failure must reach the caller.');
        } catch (RuntimeException $runtimeException) {
            self::assertSame('domain failure', $runtimeException->getMessage());
        }

        self::assertSame([0, 0], $this->counts());
    }

    private function placeOrder(bool $fail): void
    {
        (new DbalTransactionConnectionAdapter($this->dbal))->transaction(function (ConnectionAdapterInterface $database) use ($fail): void {
            $database->execute('INSERT INTO middag_fact (name) VALUES (?)', ['placed']);
            $this->transport->send(new Envelope(new RecordCommand('placed')));

            if ($fail) {
                throw new RuntimeException('domain failure');
            }
        });
    }

    /**
     * @return array{int, int}
     */
    private function counts(): array
    {
        return [
            (int) $this->dbal->fetchOne('SELECT COUNT(*) FROM middag_fact'),
            (int) $this->dbal->fetchOne('SELECT COUNT(*) FROM middag_fact_queue'),
        ];
    }

    private function dropTables(): void
    {
        $this->dbal->executeStatement('DROP TABLE IF EXISTS middag_fact');
        $this->dbal->executeStatement('DROP TABLE IF EXISTS middag_fact_queue');
    }
}
