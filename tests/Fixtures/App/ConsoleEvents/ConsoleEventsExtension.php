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

use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Extension\Extension;

/**
 * Registers the failing command and the listener that records the console
 * events. Both are autoconfigured, so `#[AsCommand]` and `#[AsEventListener]`
 * are read the way a project's own services are.
 *
 * @internal
 */
final class ConsoleEventsExtension extends Extension
{
    public function load(array $configs, ContainerBuilder $container): void
    {
        $container->register(FailingConsoleCommand::class, FailingConsoleCommand::class)
            ->setAutoconfigured(true);

        $container->register(ConsoleErrorRecorder::class, ConsoleErrorRecorder::class)
            ->setAutoconfigured(true);
    }

    public function getAlias(): string
    {
        return 'console_events';
    }
}
