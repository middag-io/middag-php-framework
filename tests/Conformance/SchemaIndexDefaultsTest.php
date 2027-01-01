<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Conformance;

use Middag\Framework\Database\Conformance\SchemaIndexConformanceTestCase;
use Middag\Framework\Database\Contract\SchemaBuilderAdapterInterface;
use Middag\Framework\Database\PdoConnectionAdapter;
use Middag\Framework\Database\Schema\SqliteSchemaBuilderAdapter;
use PDO;

/**
 * The kit of the indexes run against {@see SqliteSchemaBuilderAdapter}.
 *
 * @internal
 */
final class SchemaIndexDefaultsTest extends SchemaIndexConformanceTestCase
{
    protected function createAdapter(): SchemaBuilderAdapterInterface
    {
        return new SqliteSchemaBuilderAdapter(new PdoConnectionAdapter(new PDO('sqlite::memory:')));
    }
}
