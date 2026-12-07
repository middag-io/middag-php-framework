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
use Middag\Framework\Tests\Persistence\Fixture\ComponentAModel;
use Middag\Framework\Tests\Persistence\Fixture\ComponentAOrder;
use Middag\Framework\Tests\Persistence\Fixture\ComponentBOrder;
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
        ComponentAModel::resetSlot();
    }

    protected function tearDown(): void
    {
        Model::resetSlot();
        ComponentAModel::resetSlot();
    }

    #[Test]
    public function withNoDispatcherTheSlotIsEmpty(): void
    {
        self::assertNull(Model::getEventDispatcher());
        self::assertNull(ComponentAOrder::getEventDispatcher());
    }

    #[Test]
    public function setAndUnsetTheDispatcher(): void
    {
        $dispatcher = new EventDispatcher();

        ComponentAModel::setEventDispatcher($dispatcher);
        self::assertSame($dispatcher, ComponentAModel::getEventDispatcher());
        self::assertSame($dispatcher, ComponentAOrder::getEventDispatcher());
        self::assertNull(ComponentBOrder::getEventDispatcher(), 'another slot is untouched');

        ComponentAModel::unsetEventDispatcher();
        self::assertNull(ComponentAModel::getEventDispatcher());
    }

    #[Test]
    public function unsetLeavesTheOtherMembersAlone(): void
    {
        $connection = new PdoConnectionAdapter(new PDO('sqlite::memory:'));
        ComponentAModel::setConnection($connection);
        ComponentAModel::setEventDispatcher(new EventDispatcher());

        ComponentAModel::unsetEventDispatcher();

        self::assertSame($connection, (new ComponentAOrder())->resolveConnection());
    }

    #[Test]
    public function resetSlotClearsAllSevenMembers(): void
    {
        ComponentAModel::setConnection(new PdoConnectionAdapter(new PDO('sqlite::memory:')));
        ComponentAModel::setCastResolver($this->createStub(ContainerInterface::class));
        ComponentAModel::setEventDispatcher(new EventDispatcher());
        $this->set('castInstances', ['X' => new stdClass()]);
        $this->set('globalScopes', ['A' => ['s' => 1]]);
        $this->set('listeners', ['A' => [['creating', 'strlen']]]);
        $this->set('mutedEvents', 1);

        ComponentAModel::resetSlot();

        self::assertNull(ComponentAModel::getConnectionResolver());
        self::assertNull(ComponentAModel::getEventDispatcher());
        foreach (['castResolver' => null, 'castInstances' => [], 'globalScopes' => [], 'listeners' => [], 'mutedEvents' => 0] as $name => $empty) {
            self::assertSame($empty, (new ReflectionProperty(ComponentAModel::class, $name))->getValue(), $name);
        }
    }

    #[Test]
    public function setCastResolverClearsTheCastCache(): void
    {
        $this->set('castInstances', ['X' => new stdClass()]);
        $container = $this->createStub(ContainerInterface::class);

        ComponentAModel::setCastResolver($container);
        self::assertSame([], (new ReflectionProperty(ComponentAModel::class, 'castInstances'))->getValue());

        $this->set('castInstances', ['X' => new stdClass()]);
        ComponentAModel::setCastResolver(null);
        self::assertSame([], (new ReflectionProperty(ComponentAModel::class, 'castInstances'))->getValue());
    }

    #[Test]
    public function theDefaultSlotWorksWithoutAComponentBase(): void
    {
        $dispatcher = new EventDispatcher();
        Model::setEventDispatcher($dispatcher);

        self::assertSame($dispatcher, Product::getEventDispatcher());
        self::assertNull(ComponentAOrder::getEventDispatcher());
    }

    private function set(string $name, mixed $value): void
    {
        (new ReflectionProperty(ComponentAModel::class, $name))->setValue(null, $value);
    }
}
