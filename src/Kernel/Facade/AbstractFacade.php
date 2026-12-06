<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Kernel\Facade;

use BadMethodCallException;
use InvalidArgumentException;
use LogicException;
use Middag\Framework\Kernel\Contract\FacadeInterface;
use Middag\Framework\Logging\ErrorLogFallbackLogger;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use ReflectionMethod;
use RuntimeException;
use Throwable;

/**
 * Static proxy to a service resolved from the DI container, as Laravel's
 * `Illuminate\Support\Facades\Facade`.
 *
 * A concrete facade declares `getFacadeAccessor()`, the id of the service it
 * resolves. Static calls are forwarded to that service; a method the service
 * does not declare as public reaches its `__call()` when it has one.
 *
 * `swap()` follows Laravel's `Facade::swap()`: the facade and every later
 * resolution of the accessor through the container (an access by id, an
 * injection into a service built after the swap) return the swapped instance,
 * by the decorator that {@see FacadeSwapPass} puts on the accessor. An object
 * built before the swap keeps what it received.
 *
 * The container and the instance cache are kept per slot, keyed by
 * {@see self::facadeSlot()}. A facade opts out of the instance cache by
 * redeclaring `protected static bool $cached = false;`.
 *
 * @see https://laravel.com/docs/facades Laravel's facades, the model
 *
 * @api
 */
abstract class AbstractFacade implements FacadeInterface
{
    /** Whether the resolved instance is cached, per facade as in Laravel. */
    protected static bool $cached = true;

    /**
     * The state of each slot: its container, the instances it resolved or
     * swapped, and the accessors it swapped.
     *
     * @var array<string, array{container: ?ContainerInterface, resolved: array<string, object>, swapped: array<string, true>}>
     */
    private static array $slots = [];

    /**
     * Forward static calls to the resolved facade instance.
     *
     * A method the instance does not declare as public (missing, protected
     * or private) is handed to the instance's __call() when it has one (a
     * macroable or proxy root); otherwise the call throws
     * BadMethodCallException, never a visibility Error.
     *
     * @param string       $method
     * @param array<mixed> $args
     *
     * @throws BadMethodCallException when the instance has no such public method and no __call()
     */
    public static function __callStatic(string $method, array $args): mixed
    {
        $instance = static::getFacadeRoot();

        if (self::isPublicMethod($instance, $method)) {
            return $instance->{$method}(...$args);
        }

        if (method_exists($instance, '__call')) {
            return $instance->__call($method, $args);
        }

        throw new BadMethodCallException(
            sprintf(
                method_exists($instance, $method)
                    ? 'Method [%s] is not public on [%s] (facade accessor: %s).'
                    : 'Method [%s] does not exist on [%s] (facade accessor: %s).',
                $method,
                $instance::class,
                static::getFacadeAccessor(),
            ),
        );
    }

    /**
     * Set the container of this facade's slot, or remove it with null.
     *
     * A slot that already holds another container gets the new one, and a
     * warning is logged through the PSR-3 logger of the new container and
     * that of the previous one (PHP's error log for one that has none),
     * without ever throwing: two kernels sharing a slot is usually a product that did not
     * declare its own slot. Before the new container is stored, the slot's
     * cached and swapped instances are cleared, as by
     * {@see self::clearResolvedInstances()}, so none of the previous container
     * leaks. Laravel's `Facade::setFacadeApplication()` keeps them, because a
     * Laravel process has one application; here several kernels can share a
     * process. Setting the same container again, or null, logs and clears
     * nothing.
     */
    public static function setFacadeContainer(?ContainerInterface $container): void
    {
        $slot = static::facadeSlot();
        $state = self::slot($slot);
        $previous = $state['container'];

        if ($container instanceof ContainerInterface && $previous instanceof ContainerInterface && $previous !== $container) {
            self::warnReplacedContainer($container, $previous, $slot);

            // Clear what the slot resolved or swapped from the previous
            // container, so no instance of it leaks into the new one.
            foreach (array_keys($state['swapped']) as $name) {
                self::forget($previous, $name);
            }

            $state['resolved'] = [];
            $state['swapped'] = [];
        }

        $state['container'] = $container;
        self::$slots[$slot] = $state;
    }

    /**
     * Get the resolved facade root instance.
     */
    public static function getFacadeRoot(): object
    {
        return static::resolveFacadeInstance(static::getFacadeAccessor());
    }

    /**
     * Swap the facade root, as Laravel's `Facade::swap()`.
     *
     * The facade returns `$instance` from now on. When the slot has a
     * container, the instance is also the override of the accessor there:
     * every later resolution of the accessor id returns it, and so does a
     * service built after the swap that receives the accessor. An object built
     * before the swap keeps the instance it received.
     *
     * The rules of which swaps are accepted live in {@see FacadeSwapRegistry::swap()}.
     *
     * @throws InvalidArgumentException when the accessor names a class or an interface that `$instance` is not
     * @throws LogicException           when the slot has a container in which the accessor is not a registered accessor
     */
    public static function swap(object $instance): void
    {
        $accessor = static::getFacadeAccessor();
        $slot = static::facadeSlot();
        $state = self::slot($slot);

        if ($state['container'] instanceof ContainerInterface) {
            self::registry($state['container'], $accessor)->swap($accessor, $instance);
            $state['swapped'][$accessor] = true;
        }

        $state['resolved'][$accessor] = $instance;
        self::$slots[$slot] = $state;
    }

    /**
     * Drop the cached instance and the swap override of an accessor: the next
     * resolution returns the original service.
     *
     * A service built while the swap was active keeps the swapped instance.
     *
     * @param null|string $name the accessor; this facade's own when null
     */
    public static function clearResolvedInstance(?string $name = null): void
    {
        $name ??= static::getFacadeAccessor();
        $slot = static::facadeSlot();
        $state = self::slot($slot);

        unset($state['resolved'][$name]);

        if (isset($state['swapped'][$name])) {
            self::forget($state['container'], $name);

            unset($state['swapped'][$name]);
        }

        self::$slots[$slot] = $state;
    }

    /**
     * Drop every cached instance and swap override of this facade's slot.
     */
    public static function clearResolvedInstances(): void
    {
        $slot = static::facadeSlot();
        $state = self::slot($slot);

        foreach (array_keys($state['swapped']) as $name) {
            self::forget($state['container'], $name);
        }

        $state['resolved'] = [];
        $state['swapped'] = [];
        self::$slots[$slot] = $state;
    }

    /**
     * The slot of a facade class: the value its `facadeSlot()` returns.
     *
     * A composition reads it to refuse, in a host product, a facade class
     * that would use the default slot (`AbstractFacade::class`).
     *
     * @param class-string $facadeClass
     *
     * @throws InvalidArgumentException when the class is not a facade of this hierarchy
     */
    public static function slotOf(string $facadeClass): string
    {
        if (!is_a($facadeClass, self::class, true)) {
            throw new InvalidArgumentException(sprintf('The class [%s] does not extend %s.', $facadeClass, self::class));
        }

        return $facadeClass::facadeSlot();
    }

    /**
     * The class whose slot this facade uses. A product with its own kernel
     * declares an abstract facade base that returns its own class here.
     */
    protected static function facadeSlot(): string
    {
        return self::class;
    }

    /**
     * Resolve the facade instance: a swapped or cached instance first, then
     * the container. The container result is cached when `$cached` is true.
     */
    protected static function resolveFacadeInstance(string $name): object
    {
        $slot = static::facadeSlot();
        $state = self::slot($slot);

        if (isset($state['resolved'][$name])) {
            return $state['resolved'][$name];
        }

        $container = $state['container'];

        if (!$container instanceof ContainerInterface) {
            throw new RuntimeException(sprintf(
                'Facade container not set. Call %s::setFacadeContainer() during bootstrap.',
                $slot,
            ));
        }

        $instance = $container->get($name);

        if (!is_object($instance)) {
            throw new RuntimeException(
                sprintf('Facade accessor [%s] did not resolve to an object.', $name),
            );
        }

        if (static::$cached) {
            $state['resolved'][$name] = $instance;
            self::$slots[$slot] = $state;
        }

        return $instance;
    }

    /**
     * @return array{container: ?ContainerInterface, resolved: array<string, object>, swapped: array<string, true>}
     */
    private static function slot(string $slot): array
    {
        return self::$slots[$slot] ?? ['container' => null, 'resolved' => [], 'swapped' => []];
    }

    /**
     * The swap registry of `$container`.
     *
     * @throws LogicException when the container has no registry, so no accessor of it is swappable
     */
    private static function registry(ContainerInterface $container, string $accessor): FacadeSwapRegistry
    {
        $registry = $container->has(FacadeSwapPass::REGISTRY_ID) ? $container->get(FacadeSwapPass::REGISTRY_ID) : null;

        if (!$registry instanceof FacadeSwapRegistry) {
            throw new LogicException(sprintf(
                'The facade accessor [%s] is not a registered accessor: the container was compiled without %s::register().',
                $accessor,
                FacadeSwapPass::class,
            ));
        }

        return $registry;
    }

    /**
     * Drop the override of `$name` from the registry of `$container`, when there is one.
     */
    private static function forget(?ContainerInterface $container, string $name): void
    {
        if ($container instanceof ContainerInterface && $container->has(FacadeSwapPass::REGISTRY_ID)) {
            $registry = $container->get(FacadeSwapPass::REGISTRY_ID);

            if ($registry instanceof FacadeSwapRegistry) {
                $registry->forget($name);
            }
        }
    }

    /**
     * Log that the slot's container was replaced, through the PSR-3 logger of
     * the new container and through that of the previous one, so the product
     * that lost the slot learns it from its own log. A container without a
     * logger, or whose logger cannot be read, warns through PHP's error log.
     * It never throws: a logger that fails does not stop the switch.
     */
    private static function warnReplacedContainer(ContainerInterface $container, ContainerInterface $previous, string $slot): void
    {
        $message = 'The facade slot {slot} already held another container ({previous}); it now resolves from {container}. A product with its own kernel declares its own facade slot.';
        $context = ['slot' => $slot, 'container' => $container::class, 'previous' => $previous::class];

        foreach ([$container, $previous] as $owner) {
            try {
                self::loggerOf($owner)->warning($message, $context);
            } catch (Throwable) {
                // The warning is advisory: the switch goes on.
            }
        }
    }

    /**
     * The PSR-3 logger of `$container`, or the error-log fallback when it has
     * none or reading it throws.
     */
    private static function loggerOf(ContainerInterface $container): LoggerInterface
    {
        try {
            $logger = $container->has(LoggerInterface::class) ? $container->get(LoggerInterface::class) : null;
        } catch (Throwable) {
            $logger = null;
        }

        return $logger instanceof LoggerInterface ? $logger : new ErrorLogFallbackLogger();
    }

    /**
     * Whether $method is a public method of $instance.
     */
    private static function isPublicMethod(object $instance, string $method): bool
    {
        if (!method_exists($instance, $method)) {
            return false;
        }

        return (new ReflectionMethod($instance, $method))->isPublic();
    }
}
