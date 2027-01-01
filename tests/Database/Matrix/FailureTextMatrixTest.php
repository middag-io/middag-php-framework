<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Database\Matrix;

use Closure;
use Middag\Framework\Database\Contract\ConnectionAdapterInterface;
use Middag\Framework\Database\Internal\DbalTransactionConnectionAdapter;
use Middag\Framework\Database\Internal\DriverFailure;
use Middag\Framework\Database\PdoConnectionAdapter;
use Middag\Framework\Exception\MiddagPersistenceException;
use PDO;
use PDOException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * What a real server says of a row does not leave the adapter, in the message
 * nor in the cause that the log writes. Skipped without MIDDAG_TEST_DSN.
 *
 * @internal
 */
#[CoversClass(PdoConnectionAdapter::class)]
#[CoversClass(DriverFailure::class)]
final class FailureTextMatrixTest extends TestCase
{
    private const string VALUE = 'ana@example.org';

    protected function tearDown(): void
    {
        if (MatrixConnection::dsn() !== null) {
            (new PdoConnectionAdapter(MatrixConnection::pdo()))->execute('DROP TABLE IF EXISTS middag_told');
        }
    }

    /**
     * @param array<string, mixed> $row
     */
    #[Test]
    #[DataProvider('rows')]
    public function theRowIsInNoText(array $row, string $state): void
    {
        MatrixConnection::requireDsn();

        foreach (self::adapters() as $name => $open) {
            $adapter = $open();
            $adapter->execute('DROP TABLE IF EXISTS middag_told');
            $adapter->execute('CREATE TABLE middag_told (id INTEGER NOT NULL PRIMARY KEY, email VARCHAR(50) NOT NULL UNIQUE, name VARCHAR(50) NOT NULL)');
            $adapter->insert('middag_told', ['id' => 1, 'email' => self::VALUE, 'name' => 'x']);

            foreach ([static fn (ConnectionAdapterInterface $c): int => $c->insert('middag_told', $row), static fn (ConnectionAdapterInterface $c): mixed => $c->transaction(static fn (ConnectionAdapterInterface $c): int => $c->insert('middag_told', $row))] as $write) {
                try {
                    $write($adapter);
                    self::fail('The write was accepted.');
                } catch (MiddagPersistenceException $failure) {
                    $cause = $failure->getPrevious();
                    self::assertInstanceOf(PDOException::class, $cause, $name);
                    self::assertStringNotContainsString(self::VALUE, $failure . json_encode($cause->errorInfo, JSON_THROW_ON_ERROR), $name);
                    self::assertStringNotContainsString('SQLSTATE', $failure->getMessage(), $name);
                    self::assertStringStartsWith($state, (string) $cause->getCode(), $name);
                }
            }
        }
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string}>
     */
    public static function rows(): iterable
    {
        yield 'an empty required field' => [['id' => 2, 'email' => self::VALUE, 'name' => null], '23'];

        yield 'a repeated value' => [['id' => 2, 'email' => self::VALUE, 'name' => 'x'], '23'];
    }

    /**
     * PostgreSQL refuses everything after a failure that the adapter did not see.
     */
    #[Test]
    public function aFailureOutsideTheAdapterRefusesTheCommitWithNoTextOfTheServer(): void
    {
        MatrixConnection::requireDsn();
        $pdo = MatrixConnection::pdo();

        if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'pgsql') {
            self::markTestSkipped('Only PostgreSQL ends the transaction.');
        }

        try {
            (new PdoConnectionAdapter($pdo))->transaction(static function () use ($pdo): void {
                try {
                    $pdo->exec("SELECT CAST('" . self::VALUE . "' AS integer)");
                } catch (PDOException) {
                }
            });
            self::fail('It was committed.');
        } catch (MiddagPersistenceException $failure) {
            self::assertSame('A statement failed inside the transaction, which cannot commit.', $failure->getMessage());
            self::assertStringNotContainsString(self::VALUE, (string) preg_replace('/^#.*$/m', '', (string) $failure));
        }
    }

    /**
     * The text of a trigger is of who wrote it.
     */
    #[Test]
    public function theTextOfATriggerIsInNoText(): void
    {
        MatrixConnection::requireDsn();
        $pdo = MatrixConnection::pdo();
        $adapter = new PdoConnectionAdapter($pdo);
        $adapter->execute('DROP TABLE IF EXISTS middag_told');
        $adapter->execute('CREATE TABLE middag_told (id INTEGER NOT NULL PRIMARY KEY, email VARCHAR(50) NOT NULL)');

        if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'pgsql') {
            $pdo->exec("CREATE OR REPLACE FUNCTION middag_told_no() RETURNS trigger AS $$ BEGIN RAISE EXCEPTION '% is not welcome', NEW.email; END $$ LANGUAGE plpgsql");
            $pdo->exec('CREATE TRIGGER middag_told_no BEFORE INSERT ON middag_told FOR EACH ROW EXECUTE FUNCTION middag_told_no()');
        } else {
            $pdo->exec("CREATE TRIGGER middag_told_no BEFORE INSERT ON middag_told FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = NEW.email");
        }

        try {
            $adapter->insert('middag_told', ['id' => 1, 'email' => self::VALUE]);
            self::fail('The write was accepted.');
        } catch (MiddagPersistenceException $failure) {
            self::assertInstanceOf(PDOException::class, $cause = $failure->getPrevious());
            self::assertStringNotContainsString(self::VALUE, $failure . json_encode($cause->errorInfo, JSON_THROW_ON_ERROR));
        }
    }

    /**
     * @return array<string, Closure(): ConnectionAdapterInterface>
     */
    private static function adapters(): array
    {
        return [
            'over PDO' => static fn (): ConnectionAdapterInterface => new PdoConnectionAdapter(MatrixConnection::pdo()),
            'standalone composition' => static fn (): ConnectionAdapterInterface => new DbalTransactionConnectionAdapter(MatrixConnection::dbal()),
        ];
    }
}
