<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Bus\DependencyInjection;

use Middag\Framework\Kernel\FrameworkDefaults;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * The messenger defaults of {@see FrameworkDefaults}: the
 * definitions and a default configuration (one bus, `messenger.bus.default`, no
 * transport, so every message is handled inline), each step guarded so a host that
 * already called {@see MessengerDefinitions::register()} or
 * {@see MessengerConfigurator::configure()} on the builder keeps its own.
 *
 * A component that wants transports calls the two registrars itself, before the
 * defaults.
 *
 * @internal
 */
final class MessengerServices
{
    public static function register(ContainerBuilder $container, ?MessengerOptions $options = null): void
    {
        if (!$container->hasDefinition(MessengerDefinitions::SENDERS_LOCATOR)) {
            MessengerDefinitions::register($container);
        }

        if ($container->findTaggedServiceIds('messenger.bus') === []) {
            MessengerConfigurator::configure($container, $options ?? new MessengerOptions());
        }
    }
}
