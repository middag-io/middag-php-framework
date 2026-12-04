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
use Middag\Framework\Tests\Persistence\Fixture\Product;
use Middag\Framework\Tests\Persistence\Fixture\ProductAModel;
use Middag\Framework\Tests\Persistence\Fixture\ProductAOrder;
use Middag\Framework\Tests\Persistence\Fixture\ProductBOrder;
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
        ProductAModel::resetSlot();
    }

    protected function tearDown(): void
    {
        Model::resetSlot();
        ProductAModel::resetSlot();
    }

    #[Test]
    public function withNoDispatcherTheSlotIsEmpty(): void
    {
        self::assertNull(Model::getEventDispatcher());
        self::assertNull(ProductAOrder::getEventDispatcher());
    }

    #[Test]
    public function setAndUnsetTheDispatcher(): void
    {
        $dispatcher = new EventDispatcher();

        ProductAModel::setEventDispatcher($dispatcher);
        self::assertSame($dispatcher, ProductAModel::getEventDispatcher());
        self::assertSame($dispatcher, ProductAOrder::getEventDispatcher());
        self::assertNull(ProductBOrder::getEventDispatcher(), 'another slot is untouched');

        ProductAModel::unsetEventDispatcher();
        self::assertNull(ProductAModel::getEventDispatcher());
    }

    #[Test]
    public function unsetLeavesTheOtherMembersAlone(): void
    {
        $connection = new PdoConnectionAdapter(new PDO('sqlite::memory:'));
        ProductAModel::setConnection($connection);
        ProductAModel::setEventDispatcher(new EventDispatcher());

        ProductAModel::unsetEventDispatcher();

        self::assertSame($connection, (new ProductAOrder())->resolveConnection());
    }

    #[Test]
    public function resetSlotClearsAllSevenMembers(): void
    {
        ProductAModel::setConnection(new PdoConnectionAdapter(new PDO('sqlite::memory:')));
        ProductAModel::setCastResolver($this->createStub(ContainerInterface::class));
        ProductAModel::setEventDispatcher(new EventDispatcher());
        $this->set('castInstances', ['X' => new stdClass()]);
        $this->set('globalScopes', ['A' => ['s' => 1]]);
        $this->set('listeners', ['A' => [['creating', 'strlen']]]);
        $this->set('mutedEvents', 1);

        ProductAModel::resetSlot();

        self::assertNull(ProductAModel::getConnectionResolver());
        self::assertNull(ProductAModel::getEventDispatcher());
        foreach (['castResolver' => null, 'castInstances' => [], 'globalScopes' => [], 'listeners' => [], 'mutedEvents' => 0] as $name => $empty) {
            self::assertSame($empty, (new ReflectionProperty(ProductAModel::class, $name))->getValue(), $name);
        }
    }

    #[Test]
    public function setCastResolverClearsTheCastCache(): void
    {
        $this->set('castInstances', ['X' => new stdClass()]);
        $container = $this->createStub(ContainerInterface::class);

        ProductAModel::setCastResolver($container);
        self::assertSame([], (new ReflectionProperty(ProductAModel::class, 'castInstances'))->getValue());

        $this->set('castInstances', ['X' => new stdClass()]);
        ProductAModel::setCastResolver(null);
        self::assertSame([], (new ReflectionProperty(ProductAModel::class, 'castInstances'))->getValue());
    }

    #[Test]
    public function theDefaultSlotWorksWithoutAProductBase(): void
    {
        $dispatcher = new EventDispatcher();
        Model::setEventDispatcher($dispatcher);

        self::assertSame($dispatcher, Product::getEventDispatcher());
        self::assertNull(ProductAOrder::getEventDispatcher());
    }

    private function set(string $name, mixed $value): void
    {
        (new ReflectionProperty(ProductAModel::class, $name))->setValue(null, $value);
    }
}
