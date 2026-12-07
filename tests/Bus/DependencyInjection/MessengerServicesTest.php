<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Bus\DependencyInjection;

use Middag\Framework\Bus\DependencyInjection\MessengerDefinitions;
use Middag\Framework\Bus\DependencyInjection\MessengerOptions;
use Middag\Framework\Bus\DependencyInjection\MessengerServices;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * The messenger defaults: on an empty builder they register the definitions
 * and one bus, and every step is guarded, so a host that registered either
 * part first keeps its own.
 *
 * @internal
 */
#[CoversClass(MessengerServices::class)]
final class MessengerServicesTest extends TestCase
{
    #[Test]
    public function anEmptyBuilderGetsTheDefinitionsAndOneDefaultBus(): void
    {
        $container = new ContainerBuilder();

        MessengerServices::register($container);

        self::assertTrue($container->hasDefinition(MessengerDefinitions::SENDERS_LOCATOR));
        self::assertSame(['messenger.bus.default'], array_keys($container->findTaggedServiceIds('messenger.bus')));
    }

    #[Test]
    public function aHostThatRegisteredTheDefinitionsKeepsThem(): void
    {
        $container = new ContainerBuilder();
        MessengerDefinitions::register($container);
        $own = $container->getDefinition(MessengerDefinitions::SENDERS_LOCATOR);
        $own->addTag('acme.marker');

        MessengerServices::register($container);

        self::assertSame($own, $container->getDefinition(MessengerDefinitions::SENDERS_LOCATOR));
        self::assertTrue($own->hasTag('acme.marker'));
        self::assertNotSame([], $container->findTaggedServiceIds('messenger.bus'), 'the bus step still runs');
    }

    #[Test]
    public function aHostThatConfiguredABusKeepsItAndGetsNoSecondOne(): void
    {
        $container = new ContainerBuilder();
        $container->register('acme.bus', 'stdClass')->addTag('messenger.bus');

        MessengerServices::register($container, new MessengerOptions());

        self::assertSame(['acme.bus'], array_keys($container->findTaggedServiceIds('messenger.bus')));
        self::assertTrue($container->hasDefinition(MessengerDefinitions::SENDERS_LOCATOR), 'the definitions step still runs');
    }

    #[Test]
    public function aSecondCallChangesNothing(): void
    {
        $container = new ContainerBuilder();
        MessengerServices::register($container);
        $definitions = $container->getDefinitions();

        MessengerServices::register($container);

        self::assertSame(array_keys($definitions), array_keys($container->getDefinitions()));
    }
}
