<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Conformance;

use Doctrine\DBAL\DriverManager;
use Middag\Framework\Database\Conformance\SchemaIndexConformanceTestCase;
use Middag\Framework\Database\Contract\SchemaBuilderAdapterInterface;
use Middag\Framework\Database\Schema\DbalSchemaBuilderAdapter;

/**
 * The kit of the indexes run against {@see DbalSchemaBuilderAdapter}.
 *
 * @internal
 */
final class SchemaIndexDbalTest extends SchemaIndexConformanceTestCase
{
    protected function createAdapter(): SchemaBuilderAdapterInterface
    {
        return new DbalSchemaBuilderAdapter(DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]));
    }
}
