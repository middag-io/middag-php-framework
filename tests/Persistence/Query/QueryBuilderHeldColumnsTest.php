<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Persistence\Query;

use Closure;
use Middag\Framework\Database\Contract\ConnectionAdapterInterface;
use Middag\Framework\Persistence\Query\QueryBuilder;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Which columns a write by id may carry with the values that a model knows.
 *
 * @internal
 */
final class QueryBuilderHeldColumnsTest extends TestCase
{
    /**
     * @param list<string> $columns
     */
    #[Test]
    #[DataProvider('conditions')]
    public function onlyPlainColumnsComparedByValueAreNamed(Closure $conditions, array $columns): void
    {
        $query = QueryBuilder::on(self::createStub(ConnectionAdapterInterface::class), 'notes');
        $conditions($query);

        self::assertSame($columns, $query->columnsHeldByValue());
    }

    /**
     * @return iterable<string, array{Closure, list<string>}>
     */
    public static function conditions(): iterable
    {
        yield 'equal, in and null' => [static fn (QueryBuilder $q): QueryBuilder => $q->where('tenant', 1)->whereIn('kind', ['a'])->whereNull('gone'), ['tenant', 'kind', 'gone']];

        yield 'a group joined by and' => [static fn (QueryBuilder $q): QueryBuilder => $q->where(static fn (QueryBuilder $group): QueryBuilder => $group->where('tenant', 1)), ['tenant']];

        yield 'another operator, not in, not null' => [static fn (QueryBuilder $q): QueryBuilder => $q->where('at', '<=', 1)->whereNotIn('kind', ['a'])->whereNotNull('gone'), []];

        yield 'an or' => [static fn (QueryBuilder $q): QueryBuilder => $q->where('tenant', 1)->orWhere('tenant', 2), []];
    }
}
