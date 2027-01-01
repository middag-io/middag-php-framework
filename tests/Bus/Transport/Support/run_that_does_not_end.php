<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

use Middag\Framework\Bus\Schedule\ScheduleTurns;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\NativeClock;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\FlockStore;

require dirname(__DIR__, 4) . '/vendor/autoload.php';

// Takes the turn of a task and never ends: the test kills this process.
$turns = new ScheduleTurns(new LockFactory(new FlockStore((string) $argv[1])), new ArrayAdapter(), new NativeClock(), 'app');

if ($turns->take('task')) {
    echo "the work began\n";
}

sleep(60);
