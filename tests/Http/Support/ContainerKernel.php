<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Http\Support;

use Closure;
use Middag\Framework\Http\Contract\AuthenticatorInterface;
use Middag\Framework\Http\Controller\AbstractController;
use Middag\Framework\Http\Psr15\Psr15RequestHandler;
use Middag\Framework\Kernel\Container\ControllerLocatorPass;
use Middag\Framework\Kernel\Container\KernelPasses;
use Middag\Framework\Kernel\Contract\HostComponentContextInterface;
use Middag\Framework\Tests\Conformance\Fixture\FixtureHostComponentContext;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\Compiler\PassConfig;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\RouteCollection;

/**
 * The framework's HTTP kernel built the way a host builds it: a
 * `ContainerBuilder` with the host bindings, then `KernelPasses::register()`,
 * then the compile. Controllers are services tagged
 * `controller.service_arguments`; `kernel.debug` is a parameter; the
 * renderer, the authenticator and the logger are services the caller binds
 * first.
 *
 * Requests enter through {@see Psr15RequestHandler}, so a test keeps asserting
 * on PSR-7 messages.
 *
 * @internal
 */
final readonly class ContainerKernel
{
    private function __construct(
        public ContainerBuilder $container,
        public RouteCollection $routes,
        public RequestContext $context,
    ) {}

    /**
     * @param list<class-string>                   $controllers controller classes, registered as tagged services
     * @param null|Closure(ContainerBuilder): void $configure   binds the host services (authenticator, renderer, logger, flash bag)
     * @param null|bool                            $debug       value of the `kernel.debug` parameter
     * @param list<CompilerPassInterface>          $passes      extra passes, run before removing
     * @param list<class-string>                   $services    public autowired and autoconfigured services (route middleware, collaborators)
     */
    public static function build(
        ?RouteCollection $routes = null,
        array $controllers = [],
        ?Closure $configure = null,
        ?bool $debug = false,
        array $passes = [],
        array $services = [],
        array $instances = [],
        ?ContainerBuilder $container = null,
        bool $accessBootCheck = true,
        bool $withComponent = true,
    ): self {
        $routes ??= new RouteCollection();
        $context = new RequestContext();

        $container ??= new ContainerBuilder();
        $container->setParameter('kernel.debug', $debug === true);

        $container->register(RouteCollection::class, RouteCollection::class)->setSynthetic(true)->setPublic(true);
        $container->register(RequestContext::class, RequestContext::class)->setSynthetic(true)->setPublic(true);

        foreach ($controllers as $controller) {
            $definition = $container->has($controller)
                ? $container->getDefinition($controller)
                : $container->register($controller, $controller)->setAutowired(true)->setPublic(true);
            $definition->addTag(ControllerLocatorPass::TAG);

            // What a host's autoconfiguration does for a controller base.
            if (is_subclass_of($controller, AbstractController::class)) {
                $definition->addTag('container.service_subscriber')
                    ->addMethodCall('setContainer', [new Reference(ContainerInterface::class)]);
            }
        }

        // A real composition knows its component (FW-015, Component state).
        if ($withComponent && !$container->has(HostComponentContextInterface::class)) {
            $container->register(HostComponentContextInterface::class, FixtureHostComponentContext::class)
                ->setArguments(['local_kernel_test', '1', \dirname(__DIR__, 3)]);
        }

        foreach ($services as $service) {
            $container->register($service, $service)->setAutowired(true)->setAutoconfigured(true)->setPublic(true);
        }

        foreach ($instances as $id => $instance) {
            $container->register($id, $instance::class)->setSynthetic(true)->setPublic(true);
        }

        if ($configure instanceof Closure) {
            $configure($container);
        }

        StubCsrfVerifier::bindWhenMissing($container, AuthenticatorInterface::class);

        KernelPasses::register($container);

        if (!$accessBootCheck) {
            AccessBootCheck::remove($container);
        }

        foreach ($passes as $pass) {
            $container->addCompilerPass($pass, PassConfig::TYPE_BEFORE_REMOVING);
        }

        $container->compile();

        // `set()` drops the definition of an id: the synthetic services get
        // their instance after the compile, before anything reads them.
        $container->set(RouteCollection::class, $routes);
        $container->set(RequestContext::class, $context);

        foreach ($instances as $id => $instance) {
            $container->set($id, $instance);
        }

        return new self($container, $routes, $context);
    }

    public function kernel(): HttpKernelInterface
    {
        $kernel = $this->container->get(HttpKernelInterface::class);
        assert($kernel instanceof HttpKernelInterface);

        return $kernel;
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        return (new Psr15RequestHandler($this->kernel()))->handle($request);
    }
}
