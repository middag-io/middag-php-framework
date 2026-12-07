<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Kernel\Fixture\TwoComponents;

use Closure;
use Middag\Framework\Bus\DependencyInjection\MessengerDefinitions;
use Middag\Framework\Http\Inertia\InertiaConfiguration;
use Middag\Framework\Kernel\Contract\HookManagerInterface;
use Middag\Framework\Kernel\Contract\HostComponentContextInterface;
use Middag\Framework\Kernel\Facade\AbstractFacade;
use Middag\Framework\Kernel\Manager\HookManager;
use Middag\Framework\Persistence\Model;
use Middag\Framework\Tests\Http\Inertia\Support\FixedSharedProps;
use Middag\Framework\Tests\Http\Inertia\Support\InertiaKernel;
use Symfony\Component\DependencyInjection\Argument\IteratorArgument;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Contracts\Service\ResetInterface;

/**
 * One component booted the way a host adapter boots it: its own container and
 * kernel, its own facade slot, Model slot and component context, and its own
 * Inertia configuration.
 *
 * @internal
 */
final readonly class Component
{
    /**
     * @param class-string<AbstractFacade> $facade     the component facade base (its slot)
     * @param class-string<AbstractFacade> $hookFacade the component hook facade
     * @param class-string<Model>          $model      the component Model base
     */
    private function __construct(
        public string $name,
        public InertiaKernel $kernel,
        public string $facade,
        public string $hookFacade,
        public string $model,
    ) {}

    /**
     * @param class-string<AbstractFacade> $facade
     * @param class-string<AbstractFacade> $hookFacade
     * @param class-string<Model>          $model
     * @param array<string, Closure>       $routes
     */
    public static function boot(string $name, string $facade, string $hookFacade, string $model, array $routes = []): self
    {
        $kernel = InertiaKernel::build(
            new InertiaConfiguration(
                version: 'v-' . $name,
                appId: 'component-' . $name,
            ),
            $routes + ['/callback' => static fn (): Response => new Response($name)],
            static function (ContainerBuilder $container) use ($name): void {
                // Each component shares its own identity through its own provider,
                // and one prop only it shares, through a second provider.
                $container->register('component.identity_props', FixedSharedProps::class)
                    ->setArguments([['identity' => 'user-of-' . $name]])
                    ->setAutoconfigured(true);
                $container->register('component.own_props', FixedSharedProps::class)
                    ->setArguments([['only-' . $name => $name]])
                    ->setAutoconfigured(true);
                $container->register(HookManagerInterface::class, HookManager::class)->setPublic(true)->addTag('middag.facade_accessor');
                $container->register(HostComponentContextInterface::class, ComponentContext::class)->setArguments([$name])->setPublic(true);

                $class = MessengerDefinitions::servicesResetterClass();

                if (null !== $class) {
                    $container->register(MessengerDefinitions::SERVICES_RESETTER, $class)
                        ->setArguments([new IteratorArgument([]), []])
                        ->setPublic(true);
                }
            },
        );

        $container = $kernel->harness->container;
        $facade::setFacadeContainer($container);

        $dispatcher = $container->get('event_dispatcher');
        \assert($dispatcher instanceof EventDispatcherInterface);
        $model::setEventDispatcher($dispatcher);

        return new self($name, $kernel, $facade, $hookFacade, $model);
    }

    public function container(): ContainerInterface
    {
        return $this->kernel->harness->container;
    }

    public function hooks(): HookManagerInterface
    {
        $hooks = $this->kernel->harness->container->get(HookManagerInterface::class);
        \assert($hooks instanceof HookManagerInterface);

        return $hooks;
    }

    public function context(): HostComponentContextInterface
    {
        $context = $this->kernel->harness->container->get(HostComponentContextInterface::class);
        \assert($context instanceof HostComponentContextInterface);

        return $context;
    }

    public function dispatcher(): object
    {
        return (object) $this->kernel->harness->container->get('event_dispatcher');
    }

    public function resetServices(): void
    {
        $resetter = $this->kernel->harness->container->get(MessengerDefinitions::SERVICES_RESETTER);
        \assert($resetter instanceof ResetInterface);
        $resetter->reset();
    }

    public function shutdown(): void
    {
        $this->facade::clearResolvedInstances();
        $this->facade::setFacadeContainer(null);
        $this->model::resetSlot();
    }
}
