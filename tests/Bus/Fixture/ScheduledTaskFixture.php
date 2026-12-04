<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Bus\Fixture;

use Symfony\Component\Scheduler\Attribute\AsCronTask;
use Symfony\Component\Scheduler\Attribute\AsPeriodicTask;

/**
 * A service called by the scheduler: a cron task on the class, a periodic task on a method.
 *
 * @internal
 */
#[AsCronTask('0 3 * * *')]
final class ScheduledTaskFixture
{
    public function __invoke(): void {}

    #[AsPeriodicTask(frequency: '1 hour')]
    public function tick(): void {}
}
