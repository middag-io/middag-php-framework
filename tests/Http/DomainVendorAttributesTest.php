<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Http;

use Middag\Framework\Tests\Http\Support\ContainerKernel;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;

/**
 * A domain class may use Symfony's own attributes: a controller marked
 * `#[AsController]` that takes `#[Autowire]` and `#[Target]` constructor
 * arguments and a `#[MapRequestPayload]` action argument compiles in the
 * framework's container and runs through the kernel (FW-001).
 *
 * @internal
 */
#[CoversNothing]
final class DomainVendorAttributesTest extends TestCase
{
    #[Test]
    public function aControllerAndAServiceWithVendorAttributesCompileAndRun(): void
    {
        $routes = new RouteCollection();
        $routes->add('vendor', new Route('/vendor', ['_controller' => [VendorAttributesController::class, 'create']], methods: ['POST']));

        $kernel = ContainerKernel::build(
            $routes,
            configure: static function (ContainerBuilder $container): void {
                $container->setParameter('app.greeting', 'hello');
                $container->register(VendorAttributesSlowClock::class, VendorAttributesSlowClock::class);
                $container->register(VendorAttributesFastClock::class, VendorAttributesFastClock::class);
                $container->registerAliasForArgument(VendorAttributesFastClock::class, VendorAttributesClock::class, 'fast');
                $container->registerAliasForArgument(VendorAttributesSlowClock::class, VendorAttributesClock::class, 'slow');
                $container->register(VendorAttributesService::class, VendorAttributesService::class)->setAutowired(true);
                // Autoconfiguration reads #[AsController] and tags the controller.
                $container->register(VendorAttributesController::class, VendorAttributesController::class)
                    ->setAutowired(true)
                    ->setAutoconfigured(true)
                    ->setPublic(true);
            },
        );

        $request = (new ServerRequest('POST', '/vendor', ['Accept' => 'application/json', 'Content-Type' => 'application/json'], '{"name":"ada"}'));
        $response = $kernel->handle($request);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('hello ada at fast', (string) $response->getBody());
    }
}

/**
 * @internal
 */
interface VendorAttributesClock
{
    public function label(): string;
}

/**
 * @internal
 */
final class VendorAttributesFastClock implements VendorAttributesClock
{
    public function label(): string
    {
        return 'fast';
    }
}

/**
 * @internal
 */
final class VendorAttributesSlowClock implements VendorAttributesClock
{
    public function label(): string
    {
        return 'slow';
    }
}

/**
 * @internal
 */
final class VendorAttributesPayload
{
    public string $name = '';
}

/**
 * @internal
 */
final readonly class VendorAttributesService
{
    public function __construct(
        #[Autowire(param: 'app.greeting')]
        private string $greeting,
        #[Target('fast')]
        private VendorAttributesClock $clock,
    ) {}

    public function greet(string $name): string
    {
        return sprintf('%s %s at %s', $this->greeting, $name, $this->clock->label());
    }
}

/**
 * @internal
 */
#[AsController]
final readonly class VendorAttributesController
{
    public function __construct(private VendorAttributesService $service) {}

    public function create(#[MapRequestPayload] VendorAttributesPayload $payload): Response
    {
        return new Response($this->service->greet($payload->name));
    }
}
