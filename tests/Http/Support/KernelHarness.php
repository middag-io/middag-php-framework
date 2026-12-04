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
use Middag\Framework\Http\Contract\ExceptionRendererInterface;
use Middag\Framework\Http\Controller\AbstractController;
use Middag\Framework\Http\Psr15\Psr15RequestHandler;
use Middag\Framework\Kernel\Container\KernelPasses;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;

/**
 * Builds the framework's HTTP kernel the way a host does: a `ContainerBuilder`
 * with the host's bindings, `KernelPasses::register()` last, one compile. The
 * controllers are services tagged `controller.service_arguments`. The PSR-15
 * edge is the entry, so PSR-7 requests and responses stay the literal
 * assertion surface of a test.
 *
 * @internal
 */
final class KernelHarness
{
    public readonly RouteCollection $routes;

    public readonly RequestContext $context;

    private bool $debug = false;

    /** @var array<string, null|object> controller class => instance (null: built by the container) */
    private array $controllers = [];

    /** @var array<string, object> */
    private array $services = [];

    private ?ExceptionRendererInterface $renderer = null;

    private ?ContainerBuilder $container = null;

    private bool $accessBootCheck = true;

    /** @var list<Closure(ContainerBuilder): void> */
    private array $configurators = [];

    private function __construct(?RouteCollection $routes, ?RequestContext $context)
    {
        $this->routes = $routes ?? new RouteCollection();
        $this->context = $context ?? new RequestContext();
    }

    /**
     * @param null|RouteCollection $routes  the route collection the kernel matches (a new one when null)
     * @param null|RequestContext  $context the shared request context (a new one when null)
     */
    public static function create(?RouteCollection $routes = null, ?RequestContext $context = null): self
    {
        return new self($routes, $context);
    }

    /**
     * @param array<string, mixed> $defaults
     * @param list<string>         $methods
     * @param array<string, mixed> $requirements
     */
    public function route(string $name, string $path, array|Closure|string $controller, array $methods = [], array $defaults = [], array $requirements = [], array $schemes = []): self
    {
        $this->routes->add($name, new Route($path, ['_controller' => $controller] + $defaults, $requirements, [], '', $schemes, $methods));

        return $this;
    }

    public function withRoute(string $name, Route $route): self
    {
        $this->routes->add($name, $route);

        return $this;
    }

    /**
     * Registers a controller class as a service tagged `controller.service_arguments`.
     *
     * @param class-string $class
     */
    public function controller(string $class, ?object $instance = null): self
    {
        $this->controllers[$class] = $instance;

        return $this;
    }

    public function service(string $id, object $instance): self
    {
        $this->services[$id] = $instance;

        return $this;
    }

    /**
     * Leaves out the boot check of the access declarations, which a harness
     * build keeps by default. Only a test whose subject is the runtime refusal
     * of a missing port opts out, and it names that in the test.
     */
    public function withoutAccessBootCheck(): self
    {
        $this->accessBootCheck = false;

        return $this;
    }

    public function debug(?bool $debug = true): self
    {
        $this->debug = $debug === true;

        return $this;
    }

    public function renderer(ExceptionRendererInterface $renderer): self
    {
        $this->renderer = $renderer;

        return $this;
    }

    public function logger(LoggerInterface $logger): self
    {
        return $this->service(LoggerInterface::class, $logger);
    }

    public function authenticator(AuthenticatorInterface $authenticator): self
    {
        return $this->service(AuthenticatorInterface::class, $authenticator);
    }

    /**
     * Extra bindings of the host, registered before the passes.
     *
     * @param Closure(ContainerBuilder): void $configure
     */
    public function configure(Closure $configure): self
    {
        $this->configurators[] = $configure;

        return $this;
    }

    /**
     * @param null|Closure(ContainerBuilder): void $configure extra bindings, before the passes
     */
    public function build(?Closure $configure = null): self
    {
        $container = new ContainerBuilder();
        $container->setParameter('kernel.debug', $this->debug);

        $synthetic = [RouteCollection::class => $this->routes, RequestContext::class => $this->context] + $this->services;

        if ($this->renderer instanceof ExceptionRendererInterface) {
            $synthetic[ExceptionRendererInterface::class] = $this->renderer;
        }

        foreach ($synthetic as $id => $instance) {
            $container->register($id, $instance::class)->setSynthetic(true)->setPublic(true);
        }

        foreach ($this->controllers as $class => $instance) {
            $definition = $container->register($class, $class)->addTag('controller.service_arguments');

            // What a host's autoconfiguration does for a controller base.
            if (is_subclass_of($class, AbstractController::class)) {
                $definition->addTag('container.service_subscriber')
                    ->addMethodCall('setContainer', [new Reference(ContainerInterface::class)]);
            }

            if ($instance !== null) {
                $definition->setSynthetic(true)->setPublic(true);
            }
        }

        foreach ([...$this->configurators, $configure] as $configurator) {
            if ($configurator instanceof Closure) {
                $configurator($container);
            }
        }

        StubCsrfVerifier::bindWhenMissing($container, AuthenticatorInterface::class);

        KernelPasses::register($container);

        if (!$this->accessBootCheck) {
            AccessBootCheck::remove($container);
        }

        $container->compile();

        // `set()` drops the definition of an id, so a synthetic service gets its
        // instance after the compile, before anything reads it.
        foreach ($synthetic as $id => $instance) {
            $container->set($id, $instance);
        }

        foreach (array_filter($this->controllers) as $class => $instance) {
            $container->set($class, $instance);
        }

        $this->container = $container;

        return $this;
    }

    public function container(): ContainerBuilder
    {
        return $this->container ?? $this->build()->container();
    }

    public function kernel(): HttpKernelInterface
    {
        $kernel = $this->container()->get(HttpKernelInterface::class);
        assert($kernel instanceof HttpKernelInterface);

        return $kernel;
    }

    /**
     * Handles a PSR-7 request through the PSR-15 edge.
     */
    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        return (new Psr15RequestHandler($this->kernel()))->handle($request);
    }

    /**
     * Handles an HttpFoundation request as a main request, catching.
     */
    public function handleRequest(Request $request, bool $catch = true): Response
    {
        return $this->kernel()->handle($request, HttpKernelInterface::MAIN_REQUEST, $catch);
    }
}
