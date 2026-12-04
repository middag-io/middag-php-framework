<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Http\ArgumentResolver;

use Middag\Framework\Http\ArgumentResolver\InertiaValueResolver;
use Middag\Framework\Tests\Http\ArgumentResolver\Fixture\Greeter;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\ControllerMetadata\ArgumentMetadata;

/**
 * @internal
 */
#[CoversClass(InertiaValueResolver::class)]
final class InertiaValueResolverTest extends TestCase
{
    #[Test]
    public function returnsTheTaggedEntryService(): void
    {
        $entry = new Greeter();
        $resolver = new InertiaValueResolver(new ServiceLocator([Greeter::class => static fn (): Greeter => $entry]));

        self::assertSame([$entry], $resolver->resolve(new Request(), new ArgumentMetadata('entry', Greeter::class, false, false, null)));
    }

    #[Test]
    public function taggedOnly(): void
    {
        $resolver = new InertiaValueResolver(new ServiceLocator([]));

        self::assertSame([], $resolver->resolve(new Request(), new ArgumentMetadata('entry', Greeter::class, false, false, null)));
    }

    #[Test]
    public function anUntypedAndAVariadicArgumentAreLeftAlone(): void
    {
        $resolver = new InertiaValueResolver(new ServiceLocator([Greeter::class => static fn (): Greeter => new Greeter()]));

        self::assertSame([], $resolver->resolve(new Request(), new ArgumentMetadata('entry', null, false, false, null)));
        self::assertSame([], $resolver->resolve(new Request(), new ArgumentMetadata('entry', Greeter::class, true, false, null)));
    }

    #[Test]
    public function worksForAClosureBecauseItDoesNotUseTheArgumentLocator(): void
    {
        $entry = new Greeter();
        $resolver = new InertiaValueResolver(new ServiceLocator([Greeter::class => static fn (): Greeter => $entry]));
        $request = new Request(attributes: ['_controller' => static fn (Greeter $entry): string => 'x']);

        self::assertSame([$entry], $resolver->resolve($request, new ArgumentMetadata('entry', Greeter::class, false, false, null)));
    }
}
