<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Conformance\Violation;

use Middag\Framework\Database\Conformance\SchemaIndexConformanceTestCase;
use Middag\Framework\Database\Contract\SchemaBuilderAdapterInterface;
use Middag\Framework\Database\PdoConnectionAdapter;
use Middag\Framework\Database\Schema\SqliteSchemaBuilderAdapter;
use PDO;

/**
 * A host that names the indexes, fails for one that does not exist, and drops by the
 * name alone.
 *
 * @internal
 */
final class SchemaIndexViolation extends SchemaIndexConformanceTestCase implements ViolatesTheKit
{
    public static function brokenClauses(): array
    {
        return [
            'toDropAnIndexThatDoesNotExistIsNotAnError',
            'toDropAnIndexWithoutItsColumnsIsRefused',
            'toGiveAnIndexAnotherNameRunsAgain',
            'theNameOfOneIndexWithTheColumnsOfAnotherDropsNoneByMistake',
        ];
    }

    protected function hostNamesTheIndexes(): bool
    {
        return true;
    }

    protected function createAdapter(): SchemaBuilderAdapterInterface
    {
        return new StrictIndexAdapter(new SqliteSchemaBuilderAdapter(new PdoConnectionAdapter(new PDO('sqlite::memory:'))));
    }
}
