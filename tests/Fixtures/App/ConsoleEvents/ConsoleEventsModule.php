<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Fixtures\App\ConsoleEvents;

use Middag\Framework\Kernel\Module\AbstractModule;
use Symfony\Component\DependencyInjection\Extension\ExtensionInterface;

/**
 * A module whose only purpose is to put a failing console command and an
 * `#[AsEventListener]` on the console events into the composition.
 *
 * @internal
 */
final class ConsoleEventsModule extends AbstractModule
{
    protected const MODULE_IDNUMBER = 'console_events';

    public function getContainerExtension(): ExtensionInterface
    {
        return new ConsoleEventsExtension();
    }
}
