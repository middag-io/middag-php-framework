<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

$resolver = 'src/Kernel/Bootstrap/EnvConfigResolver.php';

return [
    'zero is read as absent' => [
        [$resolver, "(\$allowEmpty || (string) \$value !== '')", '($allowEmpty || !empty($value))'],
    ],
    'an empty value is never an answer' => [
        'by' => ['s12'],
        [$resolver, "(\$allowEmpty || (string) \$value !== '')", "(string) \$value !== ''"],
    ],
];
