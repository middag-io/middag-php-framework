<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Http\Resolver;

use Middag\Framework\Http\ArgumentResolver\InertiaValueResolver;
use Middag\Framework\Http\Inertia\InertiaFactory;
use Middag\Framework\Tests\Http\Support\KernelHarness;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\ControllerMetadata\ArgumentMetadata;

/**
 * Injects Inertia services of the tagged locator; everything else is declined
 * and left to the next resolver.
 *
 * @internal
 */
#[CoversClass(InertiaValueResolver::class)]
final class InertiaResolverTest extends TestCase
{
    #[Test]
    public function supportsAllowListedClassPresentInTheContainer(): void
    {
        $resolver = new InertiaValueResolver(new ServiceLocator([InertiaResolverService::class => static fn (): InertiaResolverService => new InertiaResolverService()]));

        $this->assertNotSame([], $resolver->resolve(new Request(), $this->argument(InertiaResolverService::class)));
    }

    #[Test]
    public function doesNotSupportABuiltinType(): void
    {
        $resolver = new InertiaValueResolver(new ServiceLocator([InertiaResolverService::class => static fn (): InertiaResolverService => new InertiaResolverService()]));

        $this->assertSame([], $resolver->resolve(new Request(), $this->argument('int')));
    }

    #[Test]
    public function doesNotSupportAClassAbsentFromTheAllowList(): void
    {
        $resolver = new InertiaValueResolver(new ServiceLocator([InertiaResolverService::class => static fn (): InertiaResolverService => new InertiaResolverService()]));

        $this->assertSame([], $resolver->resolve(new Request(), $this->argument(InertiaResolverOther::class)));
    }

    #[Test]
    public function doesNotSupportAnAllowListedClassTheContainerLacks(): void
    {
        $resolver = new InertiaValueResolver(new ServiceLocator([]));

        $this->assertSame([], $resolver->resolve(new Request(), $this->argument(InertiaResolverService::class)));
    }

    #[Test]
    public function defaultAllowListRecognisesTheInertiaFactory(): void
    {
        // The kernel services tag the InertiaFactory as the one Inertia entry,
        // so an action asks for it by type with no wiring of its own.
        $response = KernelHarness::create()
            ->controller(InertiaResolverController::class)
            ->route('factory', '/factory', [InertiaResolverController::class, 'factory'])
            ->handle(new ServerRequest('GET', '/factory'));

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(InertiaFactory::class, (string) $response->getBody());
    }

    #[Test]
    public function resolveReturnsTheContainerEntry(): void
    {
        $service = new InertiaResolverService();
        $resolver = new InertiaValueResolver(new ServiceLocator([InertiaResolverService::class => static fn (): InertiaResolverService => $service]));

        $this->assertSame([$service], $resolver->resolve(new Request(), $this->argument(InertiaResolverService::class)));
    }

    private function argument(string $type): ArgumentMetadata
    {
        return new ArgumentMetadata('svc', $type, false, false, null);
    }
}

final class InertiaResolverService {}

final class InertiaResolverOther {}

final class InertiaResolverController
{
    public function factory(InertiaFactory $factory): Response
    {
        return new Response($factory::class);
    }
}
