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
        ["{$persistence}/Model.php", "        \$query = \$this->newQueryWithoutScopes();\n\n        foreach (static::getGlobalScopes() as", "        \$query = \$this->newQueryWithoutScopes();\n\n        foreach ([] as"],
    ],
];
