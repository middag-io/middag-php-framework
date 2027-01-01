<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Database\Schema;

use Closure;
use Doctrine\DBAL\DriverManager;
use Middag\Framework\Database\Contract\SchemaBuilderAdapterInterface;
use Middag\Framework\Database\PdoConnectionAdapter;
use Middag\Framework\Database\Schema\DbalSchemaBuilderAdapter;
use Middag\Framework\Database\Schema\DescriptorFields;
use Middag\Framework\Database\Schema\SqliteSchemaBuilderAdapter;
use Middag\Framework\Exception\MiddagPersistenceException;
use PDO;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * An index that somebody created with no name of the table before its own. The library
 * looks for the other name, and to pass over this one in silence would leave it there.
 *
 * @internal
 */
#[CoversClass(DbalSchemaBuilderAdapter::class)]
#[CoversClass(SqliteSchemaBuilderAdapter::class)]
#[CoversClass(DescriptorFields::class)]
final class SchemaIndexBareNameTest extends TestCase
{
    /**
     * @param Closure(PDO, string): SchemaBuilderAdapterInterface $adapter
     */
    #[Test]
    #[DataProvider('adapters')]
    public function anIndexWithoutTheNameOfTheTableIsRefusedAndSaid(Closure $adapter): void
    {
        $file = (string) tempnam(sys_get_temp_dir(), 'mfw-index-');

        try {
            $pdo = new PDO('sqlite:' . $file);
            $pdo->exec('CREATE TABLE t (id INTEGER NOT NULL PRIMARY KEY, scope INT, sort INT)');
            $pdo->exec('CREATE INDEX scopesort ON t (scope, sort)');
            $pdo->exec('CREATE INDEX another ON t (scope)');
            $schema = $adapter($pdo, $file);

            // Nothing is said of other columns, of another name, or of the primary key.
            $schema->dropIndex('t', 'scopesort', ['sort', 'scope']);
            $schema->dropIndex('t', 'by_scope', ['scope']);
            $schema->dropIndex('t', 'primary', ['id']);

            $message = '';

            try {
                $schema->dropIndex('t', 'scopesort', ['SCOPE', 'sort']);
            } catch (MiddagPersistenceException $refusal) {
                $message = $refusal->getMessage();
            }

            self::assertSame('The index of the table "t" has the name "scopesort", and not "t_scopesort", which this library gives: nothing was dropped. Drop it with SQL.', $message);
            self::assertTrue($schema->indexExistsOnColumns('t', ['scope', 'sort']));
            self::assertTrue($schema->indexExistsOnColumns('t', ['scope']));

            // With both, the one that the library made is dropped, and then the other is said.
            $schema->addIndex('t', ['name' => 'scopesort', 'fields' => ['scope', 'sort']]);
            $schema->dropIndex('t', 'scopesort', ['scope', 'sort']);
            $this->expectException(MiddagPersistenceException::class);
            $schema->dropIndex('t', 'scopesort', ['scope', 'sort']);
        } finally {
            unlink($file);
        }
    }

    /**
     * @return iterable<string, array{Closure(PDO): SchemaBuilderAdapterInterface}>
     */
    public static function adapters(): iterable
    {
        yield 'SQLite' => [static fn (PDO $pdo): SchemaBuilderAdapterInterface => new SqliteSchemaBuilderAdapter(new PdoConnectionAdapter($pdo))];

        yield 'DBAL' => [static fn (PDO $pdo, string $file): SchemaBuilderAdapterInterface => new DbalSchemaBuilderAdapter(DriverManager::getConnection(['driver' => 'pdo_sqlite', 'path' => $file]))];
    }
}
