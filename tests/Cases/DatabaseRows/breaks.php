<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

$library = 'src';

return [
    'a page has no largest size' => [
        ["{$library}/Persistence/Query/ListReader.php", 'min($size, $this->max)', '$size'],
    ],
    'the order of a page may tie' => [
        ["{$library}/Persistence/Query/ListReader.php", '$scoped->orderBy($lastOrder);', "\$scoped->orderBy(new Expression('RANDOM()'));"],
    ],
    'a repeated key is an error as any other' => [
        ["{$library}/Database/Schema/DbalSchemaBuilderAdapter.php", '$unique ? IndexType::UNIQUE : IndexType::REGULAR', 'IndexType::REGULAR'],
    ],
];
