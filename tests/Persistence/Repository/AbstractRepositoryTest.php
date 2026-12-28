<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Persistence\Repository;

use InvalidArgumentException;
use Middag\Framework\Database\Contract\ConnectionAdapterInterface;
use Middag\Framework\Database\PdoConnectionAdapter;
use Middag\Framework\Persistence\Contract\EntityInterface;
use Middag\Framework\Persistence\Contract\MapperInterface;
use Middag\Framework\Persistence\Mapper\AbstractMapper;
use Middag\Framework\Persistence\Repository\AbstractRepository;
use Middag\Framework\Tests\Persistence\Fixture\Note;
use Middag\Framework\Tests\Persistence\Fixture\NoteRepository;
use PDO;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[CoversClass(AbstractRepository::class)]
final class AbstractRepositoryTest extends TestCase
{
    private NoteRepository $repo;

    protected function setUp(): void
    {
        $pdo = new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        $pdo->exec('CREATE TABLE notes (id INTEGER PRIMARY KEY AUTOINCREMENT, title TEXT)');
        $pdo->exec("INSERT INTO notes (title) VALUES ('first'), ('second')");

        $this->repo = new NoteRepository(new PdoConnectionAdapter($pdo));
    }

    public function testFindReturnsHydratedEntityOrNull(): void
    {
        $note = $this->repo->find(1);

        self::assertInstanceOf(Note::class, $note);
        self::assertSame('first', $note->title);
        self::assertNull($this->repo->find(999));
    }

    public function testFindAllReturnsEntities(): void
    {
        $notes = $this->repo->findAll();

        self::assertCount(2, $notes);
        self::assertContainsOnlyInstancesOf(Note::class, $notes);
    }

    public function testSaveInsertsWhenEntityHasNoId(): void
    {
        $this->repo->save(new Note(null, 'third'));

        self::assertCount(3, $this->repo->findAll());
        self::assertSame('third', $this->repo->find(3)->title);
    }

    public function testSaveUpdatesWhenEntityHasId(): void
    {
        $this->repo->save(new Note(1, 'updated'));

        self::assertSame('updated', $this->repo->find(1)->title);
        self::assertCount(2, $this->repo->findAll());
    }

    public function testDeleteRemovesEntity(): void
    {
        $this->repo->delete(new Note(2, 'second'));

        self::assertNull($this->repo->find(2));
        self::assertCount(1, $this->repo->findAll());
    }

    public function testSaveAnswersOneRowAndTheIdOfANewRecord(): void
    {
        $result = $this->repo->save(new Note(null, 'third'));

        self::assertSame(1, $result->changed);
        self::assertSame(3, $result->newId);
        self::assertSame('third', $this->repo->find($result->newId)?->title);
    }

    public function testSaveOfAKnownRecordCountsItsRowAndHasNoNewId(): void
    {
        $result = $this->repo->save(new Note(1, 'updated'));

        self::assertSame(1, $result->changed);
        self::assertNull($result->newId);
    }

    public function testSaveOfARecordThatIsGoneChangesNothing(): void
    {
        $result = $this->repo->save(new Note(999, 'nobody'));

        self::assertFalse($result->changedAny());
        self::assertNull($result->newId);
        self::assertCount(2, $this->repo->findAll());
    }

    public function testTheSecondDeleteOfARecordChangesNothing(): void
    {
        self::assertSame(1, $this->repo->delete(new Note(2, 'second'))->changed);
        self::assertSame(0, $this->repo->delete(new Note(2, 'second'))->changed);
        self::assertSame(0, $this->repo->delete(new Note(null, 'never saved'))->changed);
    }

    public function testANewRecordOfATableThatGeneratesNoIdHasNoNewId(): void
    {
        $connection = $this->createMock(ConnectionAdapterInterface::class);
        $connection->method('insert')->willReturn(0);

        $result = (new NoteRepository($connection))->save(new Note(null, 'third'));

        self::assertSame(1, $result->changed);
        self::assertNull($result->newId);
    }

    public function testSaveRejectsARecordKeyThatIsNotAColumnNameBeforeTheConnectionSeesIt(): void
    {
        $connection = $this->createMock(ConnectionAdapterInterface::class);
        $connection->expects(self::never())->method('insert');

        $repo = new class($connection) extends AbstractRepository {
            protected function table(): string
            {
                return 'notes';
            }

            protected function mapper(): MapperInterface
            {
                return new class extends AbstractMapper {
                    public function dbToDomain(array $record, array $metadata): Note
                    {
                        return new Note(null, '');
                    }

                    public function domainToDb(EntityInterface $entity): array
                    {
                        return ['title`) VALUES ((SELECT 1))#' => 'x'];
                    }
                };
            }
        };

        $this->expectException(InvalidArgumentException::class);
        $repo->save(new Note(null, 'third'));
    }
}
