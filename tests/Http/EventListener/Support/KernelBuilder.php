<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Http\EventListener\Support;

use Closure;
use Middag\Framework\Http\DefaultExceptionRenderer;
use Middag\Framework\Http\EventListener\ControllerResultListener;
use Middag\Framework\Http\EventListener\ExceptionRenderListener;
use Middag\Framework\Http\EventListener\WrappedExceptionUnwrapListener;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpKernel\Controller\ArgumentResolver;
use Symfony\Component\HttpKernel\Controller\ArgumentResolverInterface;
use Symfony\Component\HttpKernel\Controller\ControllerResolver;
use Symfony\Component\HttpKernel\EventListener\ErrorListener;
use Symfony\Component\HttpKernel\EventListener\ResponseListener;
use Symfony\Component\HttpKernel\EventListener\RouterListener;
use Symfony\Component\HttpKernel\HttpKernel;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Routing\Matcher\UrlMatcher;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;

/**
 * Builds a Symfony `HttpKernel` the way the framework factory does, from the
 * Symfony pieces and the framework listeners under test, with no container.
 *
 * @internal
 */
final class KernelBuilder
{
    public readonly EventDispatcher $dispatcher;

    public readonly RouteCollection $routes;

    public readonly RequestContext $context;

    private ?ArgumentResolverInterface $argumentResolver = null;

    public function __construct()
    {
        $this->dispatcher = new EventDispatcher();
        $this->routes = new RouteCollection();
        $this->context = new RequestContext();
    }

    /**
     * @param array<string, mixed> $defaults
     * @param list<string>         $methods
     */
    public function route(string $name, string $path, Closure|string $controller, array $methods = [], array $defaults = []): self
    {
        $this->routes->add($name, new Route($path, ['_controller' => $controller] + $defaults, [], [], '', [], $methods));

        return $this;
    }

    /**
     * The framework's error pipeline: unwrap at 64, Symfony's `ErrorListener`
     * in status and log mode (no controller), the render listener at -64.
     *
     * @param array<class-string, array{log_level: null|string, status_code: null|int, log_channel: null|string}> $mapping
     */
    public function withErrorPipeline(?LoggerInterface $logger = null, bool $debug = false, array $mapping = [], ?ExceptionRenderListener $render = null): self
    {
        $this->dispatcher->addListener(KernelEvents::EXCEPTION, new WrappedExceptionUnwrapListener(), 64);
        $this->dispatcher->addSubscriber(new ErrorListener(null, $logger, $debug, $mapping));
        $this->dispatcher->addListener(KernelEvents::EXCEPTION, $render ?? new ExceptionRenderListener(new DefaultExceptionRenderer($debug), $debug), -64);

        return $this;
    }

    public function withViewListener(): self
    {
        $this->dispatcher->addListener(KernelEvents::VIEW, new ControllerResultListener(), 0);

        return $this;
    }

    public function withArgumentResolver(ArgumentResolverInterface $resolver): self
    {
        $this->argumentResolver = $resolver;

        return $this;
    }

    public function build(): HttpKernel
    {
        $stack = new RequestStack();

        $this->dispatcher->addSubscriber(new RouterListener(new UrlMatcher($this->routes, $this->context), $stack, $this->context));
        $this->dispatcher->addSubscriber(new ResponseListener('UTF-8'));

        return new HttpKernel($this->dispatcher, new ControllerResolver(), $stack, $this->argumentResolver ?? new ArgumentResolver(), true);
    }
}
