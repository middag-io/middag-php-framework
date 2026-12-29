<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

$persistence = 'src/Persistence';

return [
    'a query of a model has no filter' => [
        'by' => ['c01', 'c10', 'c11', 'c12'],
        ["{$persistence}/Model.php", "        \$query = \$this->newQueryWithoutScopes();\n\n        foreach (static::getGlobalScopes() as", "        \$query = \$this->newQueryWithoutScopes();\n\n        foreach ([] as"],
    ],
    'a relation has no filter' => [
        'by' => ['c10'],
        ["{$persistence}/Model.php", 'return new HasMany($instance->newQuery(), $this, $foreignKey, $localKey);', 'return new HasMany($instance->newQueryWithoutScopes(), $this, $foreignKey, $localKey);'],
    ],
    'the alternatives are not one condition before the filter' => [
        'by' => ['c12'],
        ["{$persistence}/Query/QueryBuilder.php", "if (!in_array('or', array_column(\$slice, 'boolean'), true)) {", 'if (true) {'],
    ],
];
