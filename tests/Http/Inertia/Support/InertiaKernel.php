<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Http\Inertia\Support;

use Closure;
use Middag\Framework\Http\HttpKernelFactory;
use Middag\Framework\Http\Inertia\InertiaConfiguration;
use Middag\Framework\Http\Inertia\InertiaRequestListener;
use Middag\Framework\Http\Inertia\SharedPropsProviderInterface;
use Middag\Framework\Tests\Http\Support\ContainerKernel;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\HttpKernel\TerminableInterface;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;

/**
 * One component's compiled HTTP kernel with an optional Inertia configuration
 * and routes given as closures.
 *
 * @internal
 */
final readonly class InertiaKernel
{
    private function __construct(
        public ContainerKernel $harness,
    ) {}

    /**
     * @param array<string, Closure>              $routes      path => controller
     * @param array<string, array<string, mixed>> $sharedProps provider service id => the props of a
     *                                                         {@see FixedSharedProps}, registered as a
     *                                                         private autoconfigured service
     */
    public static function build(?InertiaConfiguration $configuration, array $routes = [], ?Closure $configure = null, array $sharedProps = []): self
    {
        // A definition cannot carry a closure: a provider with a closure value
        // is a synthetic instance, tagged by hand; the others are private and
        // autoconfigured, as an application registers them.
        $instances = $configuration instanceof InertiaConfiguration ? [InertiaConfiguration::class => $configuration] : [];
        $closures = [];

        foreach ($sharedProps as $id => $props) {
            if ([] !== array_filter($props, static fn (mixed $value): bool => $value instanceof Closure)) {
                $closures[] = $id;
                $instances[$id] = new FixedSharedProps($props);
            }
        }

        if ([] !== $sharedProps) {
            $inner = $configure;
            $configure = static function (ContainerBuilder $container) use ($inner, $sharedProps, $closures): void {
                foreach ($sharedProps as $id => $props) {
                    if (in_array($id, $closures, true)) {
                        $container->getDefinition($id)->addTag(SharedPropsProviderInterface::TAG);

                        continue;
                    }

                    $container->register($id, FixedSharedProps::class)->setArguments([$props])->setAutoconfigured(true);
                }

                if ($inner instanceof Closure) {
                    $inner($container);
                }
            };
        }

        $collection = new RouteCollection();

        foreach ($routes as $path => $controller) {
            $collection->add(trim($path, '/') ?: 'home', new Route($path, ['_controller' => $controller]));
        }

        $publish = new class implements CompilerPassInterface {
            public function process(ContainerBuilder $container): void
            {
                $container->getDefinition(HttpKernelFactory::INERTIA_REQUEST_LISTENER_ID)->setPublic(true);
            }
        };

        $harness = ContainerKernel::build($collection, configure: $configure, passes: [$publish], instances: $instances);

        return new self($harness);
    }

    public function kernel(): HttpKernelInterface
    {
        return $this->harness->kernel();
    }

    public function listener(): InertiaRequestListener
    {
        $listener = $this->harness->container->get(HttpKernelFactory::INERTIA_REQUEST_LISTENER_ID);
        \assert($listener instanceof InertiaRequestListener);

        return $listener;
    }

    public function handle(Request $request, int $type = HttpKernelInterface::MAIN_REQUEST): Response
    {
        return $this->kernel()->handle($request, $type, false);
    }

    public function terminate(Request $request, Response $response): void
    {
        $kernel = $this->kernel();
        \assert($kernel instanceof TerminableInterface);
        $kernel->terminate($request, $response);
    }

    public static function inertiaRequest(string $path): Request
    {
        $request = Request::create($path);
        $request->headers->set('X-Inertia', 'true');

        return $request;
    }
}
