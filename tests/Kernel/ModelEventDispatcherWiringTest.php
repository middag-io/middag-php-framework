<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Kernel;

use Middag\Framework\Kernel\Container\EventDispatcherRegistrar;
use Middag\Framework\Kernel\ContainerFactory;
use Middag\Framework\Kernel\Contract\BootstrapInterface;
use Middag\Framework\Kernel\Module\AbstractModule;
use Middag\Framework\Persistence\Event\Created;
use Middag\Framework\Persistence\Model;
use Middag\Framework\Tests\Persistence\Fixture\ComponentAModel;
use Middag\Framework\Tests\Persistence\Fixture\ComponentBModel;
use Middag\Framework\Tests\Persistence\Fixture\Gadget;
use Middag\Framework\Tests\Persistence\Fixture\GadgetDatabase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\EventDispatcher\EventDispatcherInterface as ComponentDispatcher;

/**
 * FW-016: the kernel sets the Model event dispatcher of the component slot to
 * the container's dispatcher after the compile and before modules boot.
 *
 * @internal
 */
#[CoversClass(ContainerFactory::class)]
final class ModelEventDispatcherWiringTest extends TestCase
{
    protected function setUp(): void
    {
        Model::resetSlot();
        ComponentAModel::resetSlot();
        ComponentBModel::resetSlot();
    }

    protected function tearDown(): void
    {
        Model::resetSlot();
        ComponentAModel::resetSlot();
        ComponentBModel::resetSlot();
    }

    #[Test]
    public function aModelListenerOnTheContainerDispatcherFiresAfterBoot(): void
    {
        Model::setConnection(GadgetDatabase::create());
        $factory = new ContainerFactory();
        $container = $factory->build($this->bootstrap());

        $dispatcher = $container->get(EventDispatcherRegistrar::SERVICE_ID);
        self::assertInstanceOf(ComponentDispatcher::class, $dispatcher);
        $fired = [];
        $dispatcher->addListener(Created::class, static function (Created $event) use (&$fired): void {
            $fired[] = $event->model::class;
        });

        self::assertSame(EventDispatcherRegistrar::resolve($container), Model::getEventDispatcher());
        Gadget::create(['name' => 'wired']);

        self::assertSame([Gadget::class], $fired);
    }

    #[Test]
    public function theSlotIsSetBeforeAModuleBoots(): void
    {
        $factory = new ContainerFactory();
        $factory->build($this->bootstrap());

        $seen = [];

        $factory->bootModules([new class($seen) extends AbstractModule {
            /** @param list<mixed> $seen */
            public function __construct(private array &$seen) {}

            public function boot(): void
            {
                $this->seen[] = Model::getEventDispatcher();
            }
        }]);

        self::assertInstanceOf(EventDispatcherInterface::class, $seen[0] ?? null);
    }

    #[Test]
    public function twoComponentSlotsKeepTheirOwnDispatcher(): void
    {
        $a = new ContainerFactory(modelSlot: ComponentAModel::class);
        $b = new ContainerFactory(modelSlot: ComponentBModel::class);
        $containerA = $a->build($this->bootstrap());
        $containerB = $b->build($this->bootstrap());

        self::assertSame(EventDispatcherRegistrar::resolve($containerA), ComponentAModel::getEventDispatcher());
        self::assertSame(EventDispatcherRegistrar::resolve($containerB), ComponentBModel::getEventDispatcher());
        self::assertNotSame(ComponentAModel::getEventDispatcher(), ComponentBModel::getEventDispatcher());
        self::assertNotInstanceOf(EventDispatcherInterface::class, Model::getEventDispatcher());
    }

    #[Test]
    public function resetReleasesTheSlotOfItsOwnContainerOnly(): void
    {
        $factory = new ContainerFactory(modelSlot: ComponentAModel::class);
        $factory->build($this->bootstrap());
        $factory->reset();

        self::assertNotInstanceOf(EventDispatcherInterface::class, ComponentAModel::getEventDispatcher());

        $other = $this->createStub(EventDispatcherInterface::class);
        $factory->build($this->bootstrap());
        ComponentAModel::setEventDispatcher($other);
        $factory->reset();

        self::assertSame($other, ComponentAModel::getEventDispatcher());
    }

    private function bootstrap(): BootstrapInterface
    {
        return new class implements BootstrapInterface {
            public function configure(ContainerBuilder $builder): void {}

            public function platform(): string
            {
                return 'standalone';
            }

            public function getProjectRoot(): string
            {
                return '';
            }

            /** @return array<string, mixed> */
            public function getOptions(): array
            {
                return [];
            }
        };
    }
}
