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

/**
 * A scheduled service call that names a transport: what reaches it is a
 * `ServiceCallMessage`, which the `CommandSerializer` refuses.
 *
 * @internal
 */
#[AsCronTask('* * * * *', transports: 'async')]
final class ScheduledTaskOnTransportFixture
{
    public function __invoke(): void {}
}
