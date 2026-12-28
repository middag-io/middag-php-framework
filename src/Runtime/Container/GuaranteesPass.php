<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Runtime\Container;

use LogicException;
use Middag\Framework\Http\Client\GuardedHttpClient;
use Middag\Framework\Http\EventListener\CorsListener;
use Middag\Framework\Http\EventListener\RateLimitListener;
use Middag\Framework\Http\EventListener\RouteAccessListener;
use Middag\Framework\Http\EventListener\RouteMiddlewareListener;
use Middag\Framework\Http\EventListener\SecurityHeadersListener;
use Middag\Framework\Http\HttpClientFactory;
use Middag\Framework\Http\Inertia\InertiaRequestListener;
use Middag\Framework\Http\Inertia\XsrfCookieListener;
use Middag\Framework\Http\Security\CsrfTokenShareListener;
use Middag\Framework\Http\Security\CsrfTokenVerifierInterface;
use Middag\Framework\Http\Session\FlashShareListener;
use Middag\Framework\Http\Session\RequestSessionListener;
use Middag\Framework\Http\Session\SaveSessionListener;
use Middag\Framework\Http\Session\SessionCacheControlListener;
use Middag\Framework\Kernel\Container\EventDispatcherRegistrar;
use Middag\Framework\Kernel\EventListener\HttpResetServicesListener;
use Middag\Framework\Kernel\StartErrors;
use Middag\Framework\Logging\RedactingLogger;
use Middag\Framework\Runtime\Internal\StandaloneBootstrap;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Argument\ArgumentInterface;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\Compiler\PassConfig;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\HttpKernel\EventListener\RouterListener;
use Symfony\Component\HttpKernel\EventListener\ValidateRequestListener;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * The guarantees of the standalone composition (FW-025, Guarantees pass).
 *
 * {@see self::register()} adds it twice, so no later pass can undo what it
 * checked: last in `TYPE_BEFORE_REMOVING`, after `RegisterListenersPass` has
 * turned the listener tags into `addListener` calls on the event dispatcher,
 * with every check; and last in `TYPE_AFTER_REMOVING`, the last pass of the
 * compile, checking the listeners again (the removing passes drop the aliases
 * and unused services the other checks read, never a listener). It fails the
 * compile, naming what is missing, when a module or `config/services.php`:
 *
 * - removed a guaranteed listener, moved it to another priority or replaced
 *   its class with one that is not the guaranteed class or a subclass of it;
 * - removed the CSRF verifier or the two CSRF listeners while the parameter
 *   `middag.standalone.csrf_enabled` is true;
 * - broke the chain of `HttpClientInterface` (aliases, decorators and inner
 *   services) so it no longer reaches the guarded client of FW-023, or the
 *   chain of `LoggerInterface` so it no longer reaches {@see RedactingLogger}.
 *
 * A module can still add listeners and decorate services.
 *
 * @internal
 */
final readonly class GuaranteesPass implements CompilerPassInterface
{
    /** The pass priority within `TYPE_BEFORE_REMOVING` and `TYPE_AFTER_REMOVING`: the lowest. */
    public const int PRIORITY = \PHP_INT_MIN;

    /** How deep a chain of decorators is followed. */
    private const int MAX_DEPTH = 16;

    public function __construct(
        private bool $inertia = false,
        private bool $listenersOnly = false,
    ) {}

    /**
     * Add the full check last in `TYPE_BEFORE_REMOVING` and the listener check
     * last in `TYPE_AFTER_REMOVING`. Call it after the modules are composed.
     */
    public static function register(ContainerBuilder $container, bool $inertia): void
    {
        $container->addCompilerPass(new self($inertia), PassConfig::TYPE_BEFORE_REMOVING, self::PRIORITY);
        $container->addCompilerPass(new self($inertia, listenersOnly: true), PassConfig::TYPE_AFTER_REMOVING, self::PRIORITY);
    }

    public function process(ContainerBuilder $container): void
    {
        $csrf = $container->hasParameter(StandaloneBootstrap::CSRF_ENABLED_PARAMETER)
            ? $container->getParameter(StandaloneBootstrap::CSRF_ENABLED_PARAMETER)
            : null;

        if (!\is_bool($csrf)) {
            throw new LogicException(sprintf('The standalone guarantees need the boolean parameter "%s".', StandaloneBootstrap::CSRF_ENABLED_PARAMETER));
        }

        $errors = StartErrors::of($container);
        $listeners = $this->listeners($container);

        foreach ($this->guaranteed($container, $csrf) as [$event, $priority, $class]) {
            if (!$this->hasListener($container, $listeners, $event, $priority, $class)) {
                $errors->add(new LogicException(sprintf('The standalone composition guarantees the listener %s on "%s" at priority %d; a module or config/services.php removed, re-prioritised or replaced it.', $class, $event, $priority)));
            }
        }

        if ($this->listenersOnly) {
            $errors->settle();

            return;
        }

        if ($csrf && !$container->has(CsrfTokenVerifierInterface::class)) {
            $errors->add(new LogicException(sprintf('The standalone composition guarantees the CSRF verifier "%s"; a module or config/services.php removed it.', CsrfTokenVerifierInterface::class)));
        }

        $errors->attempt(fn () => $this->checkChain($container, HttpClientInterface::class, 'the guarded client ' . GuardedHttpClient::class, $this->isGuardedClient(...)));
        $errors->attempt(fn () => $this->checkChain($container, LoggerInterface::class, RedactingLogger::class, fn (Definition $definition): bool => $this->isA($container, $definition, RedactingLogger::class)));
        $errors->settle();
    }

    /**
     * @return list<array{0: string, 1: int, 2: class-string}> event, priority, class
     */
    private function guaranteed(ContainerBuilder $container, bool $csrf): array
    {
        $guaranteed = [
            [KernelEvents::REQUEST, 256, ValidateRequestListener::class],
            [KernelEvents::REQUEST, 250, CorsListener::class],
            [KernelEvents::REQUEST, 128, RequestSessionListener::class],
            [KernelEvents::REQUEST, 120, FlashShareListener::class],
            [KernelEvents::REQUEST, 32, RouterListener::class],
            [KernelEvents::CONTROLLER, 128, RouteAccessListener::class],
            [KernelEvents::CONTROLLER, 64, RouteMiddlewareListener::class],
            [KernelEvents::RESPONSE, -15, CorsListener::class],
            [KernelEvents::RESPONSE, -200, SecurityHeadersListener::class],
            [KernelEvents::RESPONSE, -1000, SessionCacheControlListener::class],
            [KernelEvents::RESPONSE, -1001, SaveSessionListener::class],
            [KernelEvents::TERMINATE, -1024, HttpResetServicesListener::class],
        ];

        $rateLimit = $container->hasParameter(StandaloneBootstrap::PREFIX . 'rate_limit') ? $container->getParameter(StandaloneBootstrap::PREFIX . 'rate_limit') : null;

        if (\is_array($rateLimit)) {
            $guaranteed[] = [KernelEvents::REQUEST, 252, RateLimitListener::class];
        }

        if ($csrf) {
            $guaranteed[] = [KernelEvents::CONTROLLER, 118, CsrfTokenShareListener::class];
            $guaranteed[] = [KernelEvents::RESPONSE, -100, XsrfCookieListener::class];
        }

        if ($this->inertia) {
            $guaranteed[] = [KernelEvents::REQUEST, 384, InertiaRequestListener::class];
            $guaranteed[] = [KernelEvents::REQUEST, 251, InertiaRequestListener::class];
            $guaranteed[] = [KernelEvents::VIEW, 8, InertiaRequestListener::class];
        }

        return $guaranteed;
    }

    /**
     * The `addListener` calls of the dispatcher: event, priority and service id.
     *
     * @return list<array{0: string, 1: int, 2: string}>
     */
    private function listeners(ContainerBuilder $container): array
    {
        if (!$container->has(EventDispatcherRegistrar::SERVICE_ID)) {
            throw new LogicException('The standalone composition guarantees an event dispatcher; none is defined.');
        }

        $listeners = [];

        foreach ($container->findDefinition(EventDispatcherRegistrar::SERVICE_ID)->getMethodCalls() as [$method, $arguments]) {
            if ('addListener' !== $method || !\is_string($arguments[0] ?? null) || !\is_array($arguments[1] ?? null)) {
                continue;
            }

            $callable = $arguments[1][0] ?? null;

            if ($callable instanceof ArgumentInterface) {
                $callable = $callable->getValues()[0] ?? null;
            }

            if ($callable instanceof Reference) {
                $listeners[] = [$arguments[0], (int) ($arguments[2] ?? 0), (string) $callable];
            }
        }

        return $listeners;
    }

    /**
     * @param list<array{0: string, 1: int, 2: string}> $listeners
     * @param class-string                              $class
     */
    private function hasListener(ContainerBuilder $container, array $listeners, string $event, int $priority, string $class): bool
    {
        foreach ($listeners as [$listenerEvent, $listenerPriority, $id]) {
            if ($listenerEvent === $event && $listenerPriority === $priority && $container->has($id) && $this->isA($container, $container->findDefinition($id), $class, $id)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param callable(Definition): bool $reached
     */
    private function checkChain(ContainerBuilder $container, string $id, string $expected, callable $reached): void
    {
        $visited = [];

        if (!$container->has($id) || !$this->reaches($container, $container->findDefinition($id), $reached, $visited, 0)) {
            throw new LogicException(sprintf('The standalone composition guarantees that "%s" reaches %s; a module or config/services.php replaced it or broke its decorator chain.', $id, $expected));
        }
    }

    /**
     * Whether the definition, or a service it is built from (its arguments,
     * its factory, the inner service of a decorator), satisfies `$reached`.
     *
     * @param callable(Definition): bool $reached
     * @param array<string, true>        $visited
     */
    private function reaches(ContainerBuilder $container, Definition $definition, callable $reached, array &$visited, int $depth): bool
    {
        if ($reached($definition)) {
            return true;
        }

        if ($depth >= self::MAX_DEPTH) {
            return false;
        }

        $factory = $definition->getFactory();
        $values = [$definition->getArguments(), \is_array($factory) ? $factory[0] : null];

        foreach ($this->references($values) as $value) {
            if ($value instanceof Definition) {
                if ($this->reaches($container, $value, $reached, $visited, $depth + 1)) {
                    return true;
                }

                continue;
            }

            $id = (string) $value;

            if (isset($visited[$id]) || !$container->has($id)) {
                continue;
            }

            $visited[$id] = true;

            if ($this->reaches($container, $container->findDefinition($id), $reached, $visited, $depth + 1)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return iterable<Definition|Reference>
     */
    private function references(mixed $value): iterable
    {
        if ($value instanceof Reference || $value instanceof Definition) {
            yield $value;
        } elseif ($value instanceof ArgumentInterface) {
            yield from $this->references($value->getValues());
        } elseif (\is_array($value)) {
            foreach ($value as $item) {
                yield from $this->references($item);
            }
        }
    }

    /**
     * The guarded client: its class, or {@see HttpClientFactory::create()}
     * without the private-network opt-out.
     */
    private function isGuardedClient(Definition $definition): bool
    {
        $class = $definition->getClass();

        if (\is_string($class) && is_a($class, GuardedHttpClient::class, true)) {
            return true;
        }

        if ([HttpClientFactory::class, 'create'] !== $definition->getFactory()) {
            return false;
        }

        $arguments = $definition->getArguments();

        return true !== ($arguments['$allowPrivateNetwork'] ?? $arguments[4] ?? false);
    }

    /**
     * @param class-string $class
     */
    private function isA(ContainerBuilder $container, Definition $definition, string $class, ?string $id = null): bool
    {
        $resolved = $container->getParameterBag()->resolveValue($definition->getClass() ?? $id);

        return \is_string($resolved) && is_a($resolved, $class, true);
    }
}
