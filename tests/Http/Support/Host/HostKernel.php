<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Http\Support\Host;

use Closure;
use Middag\Framework\Http\Contract\AuthenticatorInterface;
use Middag\Framework\Http\HttpKernelFactory;
use Middag\Framework\Http\Psr15\Psr15RequestHandler;
use Middag\Framework\Kernel\Container\KernelPasses;
use Middag\Framework\Kernel\FrameworkDefaults;
use Middag\Framework\Tests\Http\Support\AccessBootCheck;
use Middag\Framework\Tests\Http\Support\StubCsrfVerifier;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\Routing\RouteCollection;
use Symfony\Contracts\Service\ServiceSubscriberInterface;

/**
 * The framework's HTTP kernel built the way a host builds it: a
 * `ContainerBuilder` with the host's bindings, `FrameworkDefaults` and
 * `KernelPasses`, compiled once. Controllers are public services tagged
 * `controller.service_arguments`, route middleware are public autoconfigured
 * services, and the PSR-15 edge keeps PSR-7 request and response assertions
 * literal.
 *
 * @internal
 */
final readonly class HostKernel
{
    private Psr15RequestHandler $handler;

    private function __construct(
        public ContainerBuilder $container,
        public HttpKernelInterface $kernel,
    ) {
        $this->handler = new Psr15RequestHandler($kernel);
    }

    /**
     * @param list<class-string>                   $controllers registered as controller services
     * @param list<class-string>                   $services    registered as public autowired services (middleware, collaborators)
     * @param null|Closure(ContainerBuilder): void $configure   binds more services before the kernel services are added
     * @param null|ContainerBuilder                $container   a builder the route loader registered controllers in
     */
    public static function build(
        RouteCollection $routes,
        array $controllers = [],
        array $services = [],
        ?Closure $configure = null,
        bool $debug = false,
        ?ContainerBuilder $container = null,
        bool $accessBootCheck = true,
    ): self {
        $container ??= new ContainerBuilder();
        $container->setParameter('kernel.debug', $debug);
        $container->register(RouteCollection::class)->setSynthetic(true)->setPublic(true);

        foreach ($controllers as $class) {
            if (!$container->has($class)) {
                $container->register($class)->setAutowired(true)->setAutoconfigured(true)->setPublic(true);
            }

            $container->getDefinition($class)->addTag('controller.service_arguments');
        }

        foreach ($services as $class) {
            if (!$container->has($class)) {
                $container->register($class)->setAutowired(true)->setAutoconfigured(true)->setPublic(true);
            }
        }

        // A host that has controllers extending AbstractController registers this, as FrameworkBundle does.
        $container->registerForAutoconfiguration(ServiceSubscriberInterface::class)->addTag('container.service_subscriber');

        if ($configure instanceof Closure) {
            $configure($container);
        }

        StubCsrfVerifier::bindWhenMissing($container, AuthenticatorInterface::class);

        KernelPasses::register($container, FrameworkDefaults::register($container));

        if (!$accessBootCheck) {
            AccessBootCheck::remove($container);
        }

        $container->compile();
        $container->set(RouteCollection::class, $routes);

        $kernel = $container->get(HttpKernelFactory::KERNEL_ID);
        assert($kernel instanceof HttpKernelInterface);

        return new self($container, $kernel);
    }

    /**
     * Handles a PSR-7 request through the PSR-15 edge (catch: true).
     */
    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        return $this->handler->handle($request);
    }

    /**
     * Handles an HttpFoundation request as a main request.
     */
    public function handleRequest(Request $request, bool $catch = true): Response
    {
        return $this->kernel->handle($request, HttpKernelInterface::MAIN_REQUEST, $catch);
    }
}
