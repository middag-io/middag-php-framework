<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Persistence;

use Middag\Framework\Database\PdoConnectionAdapter;
use Middag\Framework\Persistence\Model;
use Middag\Framework\Tests\Persistence\Fixture\PluginAModel;
use Middag\Framework\Tests\Persistence\Fixture\PluginAOrder;
use Middag\Framework\Tests\Persistence\Fixture\PluginBOrder;
use Middag\Framework\Tests\Persistence\Fixture\Product;
use PDO;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use ReflectionProperty;
use stdClass;
use Symfony\Component\EventDispatcher\EventDispatcher;

/**
 * FW-016 / FW-013: the seam the Model events use. Set, unset, and resetSlot()
 * clears all seven members; setCastResolver() clears the cast cache.
 *
 * @internal
 */
#[CoversClass(Model::class)]
final class ModelEventDispatcherSlotTest extends TestCase
{
    protected function setUp(): void
    {
        Model::resetSlot();
        PluginAModel::resetSlot();
    }

    protected function tearDown(): void
    {
        Model::resetSlot();
        PluginAModel::resetSlot();
    }

    #[Test]
    public function withNoDispatcherTheSlotIsEmpty(): void
    {
        self::assertNull(Model::getEventDispatcher());
        self::assertNull(PluginAOrder::getEventDispatcher());
    }

    #[Test]
    public function setAndUnsetTheDispatcher(): void
    {
        $dispatcher = new EventDispatcher();

        PluginAModel::setEventDispatcher($dispatcher);
        self::assertSame($dispatcher, PluginAModel::getEventDispatcher());
        self::assertSame($dispatcher, PluginAOrder::getEventDispatcher());
        self::assertNull(PluginBOrder::getEventDispatcher(), 'another slot is untouched');

        PluginAModel::unsetEventDispatcher();
        self::assertNull(PluginAModel::getEventDispatcher());
    }

    #[Test]
    public function unsetLeavesTheOtherMembersAlone(): void
    {
        $connection = new PdoConnectionAdapter(new PDO('sqlite::memory:'));
        PluginAModel::setConnection($connection);
        PluginAModel::setEventDispatcher(new EventDispatcher());

        PluginAModel::unsetEventDispatcher();

        self::assertSame($connection, (new PluginAOrder())->resolveConnection());
    }

    #[Test]
    public function resetSlotClearsAllSevenMembers(): void
    {
        PluginAModel::setConnection(new PdoConnectionAdapter(new PDO('sqlite::memory:')));
        PluginAModel::setCastResolver($this->createStub(ContainerInterface::class));
        PluginAModel::setEventDispatcher(new EventDispatcher());
        $this->set('castInstances', ['X' => new stdClass()]);
        $this->set('globalScopes', ['A' => ['s' => 1]]);
        $this->set('listeners', ['A' => [['creating', 'strlen']]]);
        $this->set('mutedEvents', 1);

        PluginAModel::resetSlot();

        self::assertNull(PluginAModel::getConnectionResolver());
        self::assertNull(PluginAModel::getEventDispatcher());
        foreach (['castResolver' => null, 'castInstances' => [], 'globalScopes' => [], 'listeners' => [], 'mutedEvents' => 0] as $name => $empty) {
            self::assertSame($empty, (new ReflectionProperty(PluginAModel::class, $name))->getValue(), $name);
        }
    }

    #[Test]
    public function setCastResolverClearsTheCastCache(): void
    {
        $this->set('castInstances', ['X' => new stdClass()]);
        $container = $this->createStub(ContainerInterface::class);

        PluginAModel::setCastResolver($container);
        self::assertSame([], (new ReflectionProperty(PluginAModel::class, 'castInstances'))->getValue());

        $this->set('castInstances', ['X' => new stdClass()]);
        PluginAModel::setCastResolver(null);
        self::assertSame([], (new ReflectionProperty(PluginAModel::class, 'castInstances'))->getValue());
    }

    #[Test]
    public function theDefaultSlotWorksWithoutAPluginBase(): void
    {
        $dispatcher = new EventDispatcher();
        Model::setEventDispatcher($dispatcher);

        self::assertSame($dispatcher, Product::getEventDispatcher());
        self::assertNull(PluginAOrder::getEventDispatcher());
    }

    private function set(string $name, mixed $value): void
    {
        (new ReflectionProperty(PluginAModel::class, $name))->setValue(null, $value);
    }
}
