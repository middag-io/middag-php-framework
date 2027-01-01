<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Privacy;

use Middag\Framework\Kernel\Container\KernelPasses;
use Middag\Framework\Kernel\FrameworkDefaults;
use Middag\Framework\Privacy\DependencyInjection\PersonalDataPass;
use Middag\Framework\Privacy\PersonalData;
use Middag\Framework\Tests\Privacy\Fixture\BadNamePlace;
use Middag\Framework\Tests\Privacy\Fixture\MemoryPlace;
use Middag\Framework\Tests\Privacy\Fixture\SameNamePlace;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use stdClass;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Exception\LogicException;

/**
 * The container finds the places by their contract, and refuses at the compile
 * two places that nobody could tell apart.
 *
 * @internal
 */
#[CoversClass(PersonalDataPass::class)]
final class PersonalDataPassTest extends TestCase
{
    #[Test]
    public function aServiceThatImplementsTheContractIsAPlace(): void
    {
        $container = $this->container();
        $container->register(MemoryPlace::class, MemoryPlace::class)->setAutoconfigured(true);

        $this->assertSame(['memory'], $this->compiled($container)->names());
    }

    #[Test]
    public function aServiceWithNoAutoconfigurationIsAPlaceByItsTag(): void
    {
        $container = $this->container();
        $container->setParameter('place.class', MemoryPlace::class);
        $container->register('acme.notes', '%place.class%')->setArguments([['ana' => ['one']]])->addTag(PersonalData::PLACE_TAG);
        $container->register('acme.parent', MemoryPlace::class)->setAbstract(true)->addTag(PersonalData::PLACE_TAG);

        $this->assertSame(1, $this->compiled($container)->eraseFrom('memory', 'ana')->erased);
    }

    #[Test]
    public function anApplicationWithNoPlaceCompiles(): void
    {
        $this->assertSame([], $this->compiled($this->container())->names());
    }

    #[Test]
    public function twoPlacesWithTheSameNameFailAtTheCompile(): void
    {
        $container = $this->container();
        $container->register(MemoryPlace::class, MemoryPlace::class)->setAutoconfigured(true);
        $container->register(SameNamePlace::class, SameNamePlace::class)->setAutoconfigured(true);

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage(sprintf('"%s" and "%s" have the same name, "memory"', MemoryPlace::class, SameNamePlace::class));

        $container->compile();
    }

    #[Test]
    public function aNameThatIsNotACodeFailsAtTheCompile(): void
    {
        $container = $this->container();
        $container->register(BadNamePlace::class, BadNamePlace::class)->setAutoconfigured(true);

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage(BadNamePlace::class);

        $container->compile();
    }

    #[Test]
    public function aTaggedServiceThatIsNotAPlaceFailsAtTheCompile(): void
    {
        $container = $this->container();
        $container->register('acme.wrong', stdClass::class)->addTag(PersonalData::PLACE_TAG);

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('"acme.wrong"');

        $container->compile();
    }

    private function container(): ContainerBuilder
    {
        $container = new ContainerBuilder();
        KernelPasses::register($container, FrameworkDefaults::register($container));

        return $container;
    }

    private function compiled(ContainerBuilder $container): PersonalData
    {
        $container->compile();
        $data = $container->get(PersonalData::class);
        $this->assertInstanceOf(PersonalData::class, $data);

        return $data;
    }
}
