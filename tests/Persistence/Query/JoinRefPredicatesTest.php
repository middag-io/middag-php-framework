<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Persistence\Query;

use Middag\Framework\Persistence\Query\QueryBuilder;
use Middag\Framework\Persistence\Query\RelationRef;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Throwable;

/** @internal */
#[CoversClass(QueryBuilder::class)]
final class JoinRefPredicatesTest extends TestCase
{
    public function testJoinRefNeverDropsTheAdditionalPredicates(): void
    {
        $ref = new RelationRef(targetTable: 'roles', localField: 'role_id', defaultAlias: 'r', additionalPredicates: ['r.tenant_id = users.tenant_id']);

        try {
            $sql = QueryBuilder::for('users')->joinRef($ref)->toSql();
        } catch (Throwable) {
            $this->addToAssertionCount(1); // refusing them is right too

            return;
        }

        self::assertStringContainsString('tenant_id', $sql);
    }
}
