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
use Middag\Framework\Tests\Persistence\Fixture\PluginAModel;
use Middag\Framework\Tests\Persistence\Fixture\PluginAOrder;
use Middag\Framework\Tests\Persistence\Fixture\PluginBModel;
use Middag\Framework\Tests\Persistence\Fixture\PluginBOrder;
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
 * FW-016: the Model keeps its static state per plugin slot (the class that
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

        PluginAModel::setConnection($a);
        PluginBModel::setConnection($b);
        $containerA = $this->createStub(ContainerInterface::class);
        PluginAModel::setCastResolver($containerA);

        self::assertSame($a, (new PluginAOrder())->resolveConnection());
        self::assertSame($b, (new PluginBOrder())->resolveConnection());
        self::assertNull(Model::getConnectionResolver(), 'the default slot is untouched');
        self::assertSame($containerA, $this->member(PluginAModel::class, 'castResolver'));
        self::assertNull($this->member(PluginBModel::class, 'castResolver'));
        self::assertNull($this->member(Model::class, 'castResolver'));
    }

    #[Test]
    public function scopesAndListenersStayPerSlot(): void
    {
        $this->setMember(PluginAModel::class, 'globalScopes', ['A' => ['tenant' => 'x']]);
        $this->setMember(PluginAModel::class, 'listeners', ['A' => [['creating', 'strlen']]]);

        foreach (['globalScopes', 'listeners'] as $name) {
            self::assertNotSame([], $this->member(PluginAModel::class, $name));
            self::assertSame([], $this->member(PluginBModel::class, $name));
            self::assertSame([], $this->member(Model::class, $name));
        }
    }

    #[Test]
    public function counterIsPerSlot(): void
    {
        $this->setMember(PluginAModel::class, 'mutedEvents', 2);

        self::assertSame(2, $this->member(PluginAModel::class, 'mutedEvents'));
        self::assertSame(0, $this->member(PluginBModel::class, 'mutedEvents'));
        self::assertSame(0, $this->member(Model::class, 'mutedEvents'));
    }

    #[Test]
    public function aSubclassSharesTheStorageOfItsBase(): void
    {
        $dispatcher = new EventDispatcher();
        PluginAModel::setEventDispatcher($dispatcher);

        self::assertSame($dispatcher, PluginAOrder::getEventDispatcher());
        self::assertNull(PluginBOrder::getEventDispatcher());
        self::assertNull(Model::getEventDispatcher());
    }

    #[Test]
    public function resetSlotClearsEveryMember(): void
    {
        $this->fill(PluginAModel::class);
        $this->fill(PluginBModel::class);

        PluginAModel::resetSlot();

        foreach (['resolver' => null, 'castResolver' => null, 'castInstances' => [], 'dispatcher' => null, 'globalScopes' => [], 'listeners' => [], 'mutedEvents' => 0] as $name => $empty) {
            self::assertSame($empty, $this->member(PluginAModel::class, $name), $name);
            self::assertNotSame($empty, $this->member(PluginBModel::class, $name), $name . ' of the other slot');
        }
    }

    #[Test]
    public function anOccupiedSlotIsReplacedWithAWarning(): void
    {
        $first = $this->connection();
        $second = $this->connection();

        PluginAModel::setConnection($first);
        self::assertSame('', $this->log());

        PluginAModel::setConnection($second);
        self::assertSame($second, (new PluginAOrder())->resolveConnection());
        self::assertStringContainsString('warning', $this->log());
        self::assertStringContainsString(PluginAModel::class, $this->log());
        self::assertStringContainsString('connection resolver', $this->log());

        $containerOne = $this->createStub(ContainerInterface::class);
        $containerTwo = $this->createStub(ContainerInterface::class);
        PluginAModel::setCastResolver($containerOne);
        PluginAModel::setCastResolver($containerTwo);
        self::assertSame($containerTwo, $this->member(PluginAModel::class, 'castResolver'));
        self::assertStringContainsString('cast container', $this->log());

        $dispatcherOne = new EventDispatcher();
        $dispatcherTwo = new EventDispatcher();
        PluginAModel::setEventDispatcher($dispatcherOne);
        PluginAModel::setEventDispatcher($dispatcherTwo);
        self::assertSame($dispatcherTwo, PluginAModel::getEventDispatcher());
        self::assertStringContainsString('event dispatcher', $this->log());
    }

    #[Test]
    public function theSameValueAgainOrAnEmptySlotNeverWarns(): void
    {
        $connection = $this->connection();
        $container = $this->createStub(ContainerInterface::class);
        $dispatcher = new EventDispatcher();

        PluginAModel::setConnection($connection);
        PluginAModel::setConnection($connection);
        PluginAModel::setCastResolver($container);
        PluginAModel::setCastResolver($container);
        PluginAModel::setCastResolver(null);
        PluginAModel::setEventDispatcher($dispatcher);
        PluginAModel::setEventDispatcher($dispatcher);
        PluginAModel::unsetEventDispatcher();
        PluginAModel::setConnectionResolver(null);

        self::assertSame('', $this->log());
    }

    private function resetAll(): void
    {
        Model::resetSlot();
        PluginAModel::resetSlot();
        PluginBModel::resetSlot();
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
