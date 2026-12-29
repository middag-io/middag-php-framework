<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

return [
    'what the moment does not allow is an error of a rule' => [
        ['src/Exception/MiddagConflictException.php', 'return 409;', 'return 400;'],
    ],
];
