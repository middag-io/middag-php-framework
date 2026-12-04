<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Http\ArgumentResolver\Support;

use Closure;
use Middag\Framework\Http\ArgumentResolver\ArgumentResolverDefinitions;
use Middag\Framework\Http\Controller\LocatorControllerResolver;
use Psr\Container\ContainerInterface;
use Symfony\Component\DependencyInjection\Compiler\PassConfig;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Controller\ArgumentResolver;
use Symfony\Component\HttpKernel\HttpKernel;
use Symfony\Component\HttpKernel\HttpKernelInterface;

/**
 * Builds the real argument resolution pieces from the framework definitions on
 * a compiled container, and a Symfony `HttpKernel` over them.
 */
final readonly class ResolverHarness
{
    public EventDispatcher $dispatcher;

    private function __construct(public ContainerBuilder $container)
    {
        $this->dispatcher = new EventDispatcher();

        $payload = $this->container->get('argument_resolver.request_payload');
        assert($payload instanceof EventSubscriberInterface);
        $this->dispatcher->addSubscriber($payload);
    }

    /**
     * @param null|Closure(ContainerBuilder): void $configure registers the services under test
     */
    public static function build(?Closure $configure = null): self
    {
        $container = new ContainerBuilder();
        $container->setParameter('kernel.debug', false);

        ArgumentResolverDefinitions::register($container);
        ArgumentResolverDefinitions::registerPasses($container);

        if ($configure instanceof Closure) {
            $configure($container);
        }

        $container->addCompilerPass(
            new PublicIdsPass(['argument_resolver', 'argument_resolver.request_payload', 'middag.controller_locator', 'middag.request_serializer', 'validator']),
            PassConfig::TYPE_BEFORE_REMOVING,
        );
        $container->compile();

        return new self($container);
    }

    public function argumentResolver(): ArgumentResolver
    {
        $resolver = $this->container->get('argument_resolver');
        assert($resolver instanceof ArgumentResolver);

        return $resolver;
    }

    /**
     * Handles a request through a Symfony HttpKernel with the framework's
     * controller and argument resolvers. Exceptions propagate unless `$catch` is true (then `kernel.exception` runs).
     *
     * @param Closure|string       $controller 'Class::method' or a closure, set as `_controller`
     * @param array<string, mixed> $attributes request attributes (route values)
     */
    public function handle(Request $request, Closure|string $controller, array $attributes = [], bool $catch = false): Response
    {
        $request->attributes->set('_controller', $controller);

        foreach ($attributes as $name => $value) {
            $request->attributes->set($name, $value);
        }

        $locator = $this->container->get('middag.controller_locator');
        assert($locator instanceof ContainerInterface);

        $kernel = new HttpKernel(
            $this->dispatcher,
            new LocatorControllerResolver($locator),
            new RequestStack(),
            $this->argumentResolver(),
        );

        return $kernel->handle($request, HttpKernelInterface::MAIN_REQUEST, $catch);
    }
}
