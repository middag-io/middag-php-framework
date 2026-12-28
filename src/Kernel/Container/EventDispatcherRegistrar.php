<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Kernel\Container;

use LogicException;
use Middag\Framework\Exception\MiddagLifecycleViolationException;
use Psr\Container\ContainerInterface;
use Psr\EventDispatcher\EventDispatcherInterface as PsrEventDispatcherInterface;
use Psr\Log\LoggerInterface;
use ReflectionMethod;
use Reflector;
use Symfony\Component\Console\ConsoleEvents;
use Symfony\Component\DependencyInjection\Argument\ServiceClosureArgument;
use Symfony\Component\DependencyInjection\ChildDefinition;
use Symfony\Component\DependencyInjection\Compiler\PassConfig;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\ContainerInterface as SymfonyContainerInterface;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\EventDispatcher\DependencyInjection\AddEventAliasesPass;
use Symfony\Component\EventDispatcher\DependencyInjection\RegisterListenersPass;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\EventDispatcher\EventDispatcherInterface as ComponentEventDispatcherInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

/**
 * Registers Symfony's event dispatcher on any `ContainerBuilder`, as the
 * `ServicesBundle` of Symfony 8.1 does, plus the event aliases of the
 * `FrameworkBundle`.
 *
 * Through the three interfaces, {@see self::resolve()} and the events of the
 * models, a chain has a limit of 16 events, one inside another: past it the
 * event is not delivered, whoever dispatched it receives it back, and a warning
 * goes to the log. The service {@see self::SERVICE_ID} is Symfony's, with no limit.
 *
 * `KernelPasses::register()` calls it, so the framework's `ContainerFactory`
 * and every host that builds its own builder get the dispatcher through that
 * one call. It is idempotent: a second call on the same builder does nothing.
 *
 * @api
 */
final class EventDispatcherRegistrar
{
    /** The id of the event dispatcher service. */
    public const string SERVICE_ID = 'event_dispatcher';

    /** The parameter that marks a builder on which the registrar ran. */
    public const string REGISTERED_PARAMETER = 'middag.event_dispatcher.registered';

    private const array ALIASES = [
        ComponentEventDispatcherInterface::class,
        EventDispatcherInterface::class,
        PsrEventDispatcherInterface::class,
    ];

    /**
     * @throws LogicException when the builder already defines another event dispatcher
     */
    public static function register(ContainerBuilder $container): void
    {
        if ($container->hasParameter(self::REGISTERED_PARAMETER)) {
            return;
        }

        foreach ([self::SERVICE_ID, ...self::ALIASES] as $id) {
            if ($container->has($id)) {
                throw new LogicException(sprintf(
                    'The service "%s" is already defined, so the builder would get a second event dispatcher. Remove that definition and call %s::register().',
                    $id,
                    self::class,
                ));
            }
        }

        $container->setParameter(self::REGISTERED_PARAMETER, true);

        $container->register(self::SERVICE_ID, EventDispatcher::class)
            ->setPublic(false)
            ->addTag('container.hot_path')
            ->addTag('event_dispatcher.dispatcher', ['name' => self::SERVICE_ID])
            ->addTag(HostVisibilityPass::HOST_ENTRY_TAG);

        // What code of the application dispatches through: the same dispatcher
        // and the same listeners, with the limit. The kernel and the bus keep
        // the plain one, whose events are not inside one another.
        $container->register(LimitedEventDispatcher::SERVICE_ID, LimitedEventDispatcher::class)
            ->setArguments([
                new Reference(self::SERVICE_ID),
                new ServiceClosureArgument(new Reference(LoggerInterface::class, SymfonyContainerInterface::NULL_ON_INVALID_REFERENCE)),
            ])
            ->addTag(HostVisibilityPass::HOST_ENTRY_TAG);

        foreach (self::ALIASES as $alias) {
            $container->setAlias($alias, LimitedEventDispatcher::SERVICE_ID);
        }

        $container->registerForAutoconfiguration(EventSubscriberInterface::class)
            ->addTag('kernel.event_subscriber');
        $container->registerForAutoconfiguration(EventDispatcherInterface::class)
            ->addTag('event_dispatcher.dispatcher');
        $container->registerAttributeForAutoconfiguration(
            AsEventListener::class,
            static function (ChildDefinition $definition, AsEventListener $attribute, Reflector $reflector): void {
                $tagAttributes = get_object_vars($attribute);

                if ($reflector instanceof ReflectionMethod) {
                    if (isset($tagAttributes['method'])) {
                        throw new LogicException(sprintf('AsEventListener attribute cannot declare a method on "%s::%s()".', $reflector->class, $reflector->name));
                    }

                    $tagAttributes['method'] = $reflector->getName();
                }

                $definition->addTag('kernel.event_listener', $tagAttributes);
            },
        );

        $behaviorPass = 'Symfony\Component\DependencyInjection\Compiler\AddBehaviorDescribingTagsPass';

        if (class_exists($behaviorPass)) {
            $container->addCompilerPass(new $behaviorPass(['kernel.event_subscriber', 'kernel.event_listener']), PassConfig::TYPE_BEFORE_OPTIMIZATION, 200);
        }

        $aliases = KernelEvents::ALIASES;

        if (class_exists(ConsoleEvents::class)) {
            $aliases += ConsoleEvents::ALIASES;
        }

        $container->addCompilerPass(new AddEventAliasesPass($aliases), PassConfig::TYPE_BEFORE_OPTIMIZATION);
        $container->addCompilerPass(new RegisterListenersPass(), PassConfig::TYPE_BEFORE_REMOVING);
    }

    /**
     * The event dispatcher of `$container`, with the limit on a chain of events.
     *
     * @throws MiddagLifecycleViolationException when the container has no event dispatcher
     */
    public static function resolve(ContainerInterface $container): EventDispatcherInterface
    {
        $id = $container->has(LimitedEventDispatcher::SERVICE_ID) ? LimitedEventDispatcher::SERVICE_ID : self::SERVICE_ID;
        $dispatcher = $container->has($id) ? $container->get($id) : null;

        if (!$dispatcher instanceof EventDispatcherInterface) {
            throw new MiddagLifecycleViolationException(sprintf(
                'No event dispatcher in the container: call %s::register() (or KernelPasses::register()) on the ContainerBuilder before it compiles, in the host bootstrap that builds it.',
                self::class,
            ));
        }

        return $dispatcher;
    }
}
