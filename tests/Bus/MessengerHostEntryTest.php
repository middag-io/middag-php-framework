<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Bus;

use Middag\Framework\Kernel\Container\HostVisibilityPass;
use Middag\Framework\Tests\Bus\Fixture\HandlerLog;
use Middag\Framework\Tests\Bus\Fixture\Handlers\InvokeHandler;
use Middag\Framework\Tests\Bus\Fixture\RecordCommand;
use Middag\Framework\Tests\Bus\Support\BusContainer;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * `messenger.bus.default` carries `middag.host_entry`; the alias
 * `messenger.default_bus` does not (an alias cannot carry a tag); a host outside
 * the container reads the bus by that id (FW-008, Routing; FW-022).
 *
 * @internal
 */
#[CoversNothing]
final class MessengerHostEntryTest extends TestCase
{
    protected function setUp(): void
    {
        HandlerLog::reset();
    }

    #[Test]
    public function theDefaultBusDefinitionCarriesTheHostEntryTag(): void
    {
        $container = BusContainer::builder();

        self::assertTrue($container->getDefinition('messenger.bus.default')->hasTag(HostVisibilityPass::HOST_ENTRY_TAG));
    }

    #[Test]
    public function theAliasesCarryNoTagAndStayPrivate(): void
    {
        $container = BusContainer::builder();

        foreach (['messenger.default_bus', MessageBusInterface::class] as $alias) {
            self::assertTrue($container->hasAlias($alias), $alias);
            self::assertFalse($container->getAlias($alias)->isPublic(), $alias . ' is private: a host reads messenger.bus.default');
        }
    }

    #[Test]
    public function aHostReadsTheBusByTheDefinitionIdAfterTheCompile(): void
    {
        $container = BusContainer::build([InvokeHandler::class]);

        self::assertTrue($container->has('messenger.bus.default'));
        self::assertFalse($container->has('messenger.default_bus'), 'the alias is not a host entry');

        $bus = $container->get('messenger.bus.default');
        self::assertInstanceOf(MessageBusInterface::class, $bus);

        $bus->dispatch(new RecordCommand('host'));

        self::assertSame(['invoke:host'], HandlerLog::$calls);
    }
}
