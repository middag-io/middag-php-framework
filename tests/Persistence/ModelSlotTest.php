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

use Middag\Framework\Database\Contract\ConnectionAdapterInterface;
use Middag\Framework\Database\PdoConnectionAdapter;
use Middag\Framework\Persistence\Model;
use Middag\Framework\Persistence\OwnsModelSlot;
use Middag\Framework\Tests\Persistence\Fixture\ProductAModel;
use Middag\Framework\Tests\Persistence\Fixture\ProductAOrder;
use Middag\Framework\Tests\Persistence\Fixture\ProductBModel;
use Middag\Framework\Tests\Persistence\Fixture\ProductBOrder;
use PDO;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\CoversTrait;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use ReflectionProperty;
use stdClass;
use Symfony\Component\EventDispatcher\EventDispatcher;

/**
 * FW-016: the Model keeps its static state per product slot (the class that
 * uses OwnsModelSlot), and an occupied slot is replaced with a warning, never
 * an exception.
 *
 * @internal
 */
#[CoversClass(Model::class)]
#[CoversTrait(OwnsModelSlot::class)]
final class ModelSlotTest extends TestCase
{
    private string $logFile;

    private false|string $previousLog;

    protected function setUp(): void
    {
        $this->logFile = tempnam(sys_get_temp_dir(), 'mdg-slot');
        $this->previousLog = ini_set('error_log', $this->logFile);
        $this->resetAll();
    }

    protected function tearDown(): void
    {
        $this->resetAll();
        ini_set('error_log', $this->previousLog === false ? '' : $this->previousLog);
        @unlink($this->logFile);
    }

    #[Test]
    public function connectionAndCastContainerStayPerSlot(): void
    {
        $a = $this->connection();
        $b = $this->connection();

        ProductAModel::setConnection($a);
        ProductBModel::setConnection($b);
        $containerA = $this->createStub(ContainerInterface::class);
        ProductAModel::setCastResolver($containerA);

        self::assertSame($a, (new ProductAOrder())->resolveConnection());
        self::assertSame($b, (new ProductBOrder())->resolveConnection());
        self::assertNull(Model::getConnectionResolver(), 'the default slot is untouched');
        self::assertSame($containerA, $this->member(ProductAModel::class, 'castResolver'));
        self::assertNull($this->member(ProductBModel::class, 'castResolver'));
        self::assertNull($this->member(Model::class, 'castResolver'));
    }

    #[Test]
    public function scopesAndListenersStayPerSlot(): void
    {
        $this->setMember(ProductAModel::class, 'globalScopes', ['A' => ['tenant' => 'x']]);
        $this->setMember(ProductAModel::class, 'listeners', ['A' => [['creating', 'strlen']]]);

        foreach (['globalScopes', 'listeners'] as $name) {
            self::assertNotSame([], $this->member(ProductAModel::class, $name));
            self::assertSame([], $this->member(ProductBModel::class, $name));
            self::assertSame([], $this->member(Model::class, $name));
        }
    }

    #[Test]
    public function counterIsPerSlot(): void
    {
        $this->setMember(ProductAModel::class, 'mutedEvents', 2);

        self::assertSame(2, $this->member(ProductAModel::class, 'mutedEvents'));
        self::assertSame(0, $this->member(ProductBModel::class, 'mutedEvents'));
        self::assertSame(0, $this->member(Model::class, 'mutedEvents'));
    }

    #[Test]
    public function aSubclassSharesTheStorageOfItsBase(): void
    {
        $dispatcher = new EventDispatcher();
        ProductAModel::setEventDispatcher($dispatcher);

        self::assertSame($dispatcher, ProductAOrder::getEventDispatcher());
        self::assertNull(ProductBOrder::getEventDispatcher());
        self::assertNull(Model::getEventDispatcher());
    }

    #[Test]
    public function resetSlotClearsEveryMember(): void
    {
        $this->fill(ProductAModel::class);
        $this->fill(ProductBModel::class);

        ProductAModel::resetSlot();

        foreach (['resolver' => null, 'castResolver' => null, 'castInstances' => [], 'dispatcher' => null, 'globalScopes' => [], 'listeners' => [], 'mutedEvents' => 0] as $name => $empty) {
            self::assertSame($empty, $this->member(ProductAModel::class, $name), $name);
            self::assertNotSame($empty, $this->member(ProductBModel::class, $name), $name . ' of the other slot');
        }
    }

    #[Test]
    public function anOccupiedSlotIsReplacedWithAWarning(): void
    {
        $first = $this->connection();
        $second = $this->connection();

        ProductAModel::setConnection($first);
        self::assertSame('', $this->log());

        ProductAModel::setConnection($second);
        self::assertSame($second, (new ProductAOrder())->resolveConnection());
        self::assertStringContainsString('warning', $this->log());
        self::assertStringContainsString(ProductAModel::class, $this->log());
        self::assertStringContainsString('connection resolver', $this->log());

        $containerOne = $this->createStub(ContainerInterface::class);
        $containerTwo = $this->createStub(ContainerInterface::class);
        ProductAModel::setCastResolver($containerOne);
        ProductAModel::setCastResolver($containerTwo);
        self::assertSame($containerTwo, $this->member(ProductAModel::class, 'castResolver'));
        self::assertStringContainsString('cast container', $this->log());

        $dispatcherOne = new EventDispatcher();
        $dispatcherTwo = new EventDispatcher();
        ProductAModel::setEventDispatcher($dispatcherOne);
        ProductAModel::setEventDispatcher($dispatcherTwo);
        self::assertSame($dispatcherTwo, ProductAModel::getEventDispatcher());
        self::assertStringContainsString('event dispatcher', $this->log());
    }

    #[Test]
    public function theSameValueAgainOrAnEmptySlotNeverWarns(): void
    {
        $connection = $this->connection();
        $container = $this->createStub(ContainerInterface::class);
        $dispatcher = new EventDispatcher();

        ProductAModel::setConnection($connection);
        ProductAModel::setConnection($connection);
        ProductAModel::setCastResolver($container);
        ProductAModel::setCastResolver($container);
        ProductAModel::setCastResolver(null);
        ProductAModel::setEventDispatcher($dispatcher);
        ProductAModel::setEventDispatcher($dispatcher);
        ProductAModel::unsetEventDispatcher();
        ProductAModel::setConnectionResolver(null);

        self::assertSame('', $this->log());
    }

    private function resetAll(): void
    {
        Model::resetSlot();
        ProductAModel::resetSlot();
        ProductBModel::resetSlot();
    }

    private function connection(): ConnectionAdapterInterface
    {
        return new PdoConnectionAdapter(new PDO('sqlite::memory:'));
    }

    private function log(): string
    {
        return (string) file_get_contents($this->logFile);
    }

    private function fill(string $slot): void
    {
        $slot::setConnection($this->connection());
        $slot::setCastResolver($this->createStub(ContainerInterface::class));
        $slot::setEventDispatcher(new EventDispatcher());
        $this->setMember($slot, 'castInstances', ['X' => new stdClass()]);
        $this->setMember($slot, 'globalScopes', ['A' => ['s' => 1]]);
        $this->setMember($slot, 'listeners', ['A' => [['creating', 'strlen']]]);
        $this->setMember($slot, 'mutedEvents', 3);
    }

    private function member(string $slot, string $name): mixed
    {
        return (new ReflectionProperty($slot, $name))->getValue();
    }

    private function setMember(string $slot, string $name, mixed $value): void
    {
        (new ReflectionProperty($slot, $name))->setValue(null, $value);
    }
}
