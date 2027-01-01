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

use Middag\Framework\Database\PdoConnectionAdapter;
use Middag\Framework\Persistence\Contract\EntityInterface;
use Middag\Framework\Persistence\Contract\MapperInterface;
use Middag\Framework\Persistence\Mapper\AbstractMapper;
use Middag\Framework\Persistence\Repository\AbstractRepository;
use Middag\Framework\Tests\Persistence\Fixture\Note;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * FW-013 on a real server: save() and delete() of a repository say how many
 * rows this call changed.
 *
 * @internal
 */
final class RepositoryWriteMatrixTest extends TestCase
{
    public const string TABLE = 'middag_matrix_notes';

    private MatrixNoteRepository $repository;

    protected function setUp(): void
    {
        MatrixConnection::requireDsn();
        $pdo = MatrixConnection::pdo();
        $pdo->exec('DROP TABLE IF EXISTS ' . self::TABLE);

        $key = MatrixConnection::driver() === 'pgsql' ? 'id SERIAL PRIMARY KEY' : 'id INT AUTO_INCREMENT PRIMARY KEY';
        $pdo->exec(sprintf('CREATE TABLE %s (%s, title VARCHAR(40))', self::TABLE, $key));

        $this->repository = new MatrixNoteRepository(new PdoConnectionAdapter($pdo));
    }

    protected function tearDown(): void
    {
        if (MatrixConnection::dsn() !== null) {
            MatrixConnection::pdo()->exec('DROP TABLE IF EXISTS ' . self::TABLE);
        }
    }

    #[Test]
    public function aNewRecordCountsOneAndAnswersItsId(): void
    {
        $result = $this->repository->save(new Note(null, 'first'));

        self::assertSame(1, $result->changed);
        self::assertNotNull($result->newId);
        self::assertSame('first', $this->repository->find($result->newId)?->title);
    }

    #[Test]
    public function theSameValuesSavedTwiceCountAsTheConnectionCounts(): void
    {
        $id = $this->repository->save(new Note(null, 'first'))->newId;

        self::assertSame(1, $this->repository->save(new Note($id, 'second'))->changed);

        // The library opens no flag of its own: MySQL and MariaDB count the rows
        // that changed, PostgreSQL the rows that matched.
        $expected = MatrixConnection::driver() === 'mysql' ? 0 : 1;
        self::assertSame($expected, $this->repository->save(new Note($id, 'second'))->changed);
    }

    #[Test]
    public function theSecondDeleteOfARecordCountsNothing(): void
    {
        $id = $this->repository->save(new Note(null, 'first'))->newId;

        self::assertSame(1, $this->repository->delete(new Note($id, 'first'))->changed);
        self::assertSame(0, $this->repository->delete(new Note($id, 'first'))->changed);
        self::assertSame(0, $this->repository->save(new Note($id, 'back'))->changed);
    }
}

/**
 * @internal
 *
 * @extends AbstractRepository<Note>
 */
final class MatrixNoteRepository extends AbstractRepository
{
    protected function table(): string
    {
        return RepositoryWriteMatrixTest::TABLE;
    }

    /**
     * @return MapperInterface<Note>
     */
    protected function mapper(): MapperInterface
    {
        return new MatrixNoteMapper();
    }
}

/**
 * Writes no id: PostgreSQL refuses a null key, and the table generates it.
 *
 * @internal
 *
 * @extends AbstractMapper<Note>
 */
final class MatrixNoteMapper extends AbstractMapper
{
    public function dbToDomain(array $record, array $metadata): Note
    {
        return new Note((int) $record['id'], (string) $record['title']);
    }

    public function domainToDb(EntityInterface $entity): array
    {
        $record = $entity->toArray();
        unset($record['id']);

        return $record;
    }
}
