<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

require __DIR__ . '/autoload.php';

// The functions of PHP that the cases replace. Here, before any set, because PHP remembers which function a line
// found in its first call; and never in the file of a class, because a test of `composer test` loads every class.
require __DIR__ . '/Call/client-clock.php';

require __DIR__ . '/Files/store-faults.php';

require __DIR__ . '/Line/random-part.php';

require __DIR__ . '/Queue/transport-clock.php';
