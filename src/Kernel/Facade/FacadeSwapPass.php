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

use LogicException;
use Middag\Framework\Kernel\Container\HostVisibilityPass;
use Middag\Framework\Kernel\Contract\FacadeInterface;
use Symfony\Component\DependencyInjection\Argument\ServiceClosureArgument;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\Compiler\PassConfig;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Reference;

/**
 * Makes every facade accessor swappable, the one place that decides which
 * accessors get a decorator ({@see FacadeSwapRegistry::swap()} decides which
 * swaps are accepted).
 *
 * The accessor ids come from the facade classes given to the constructor
 * (their `getFacadeAccessor()`) and from the definitions tagged
 * `middag.facade_accessor`. An accessor that is a definition moves, with its
 * tags, to the private id `.middag.facade.inner.<id>`, and the accessor id
 * becomes an alias to it. The pass makes nothing public: it tags, and
 * {@see HostVisibilityPass}, registered right after it, publishes the
 * accessors and the registry. The pass then decorates the alias, outermost (priority `PHP_INT_MIN`), with a
 * non-shared service built by {@see FacadeSwapRegistry::resolve()}: the swap
 * override when there is one, the original shared service otherwise. Every
 * path that resolves the id goes through the decorator: the facade root, an
 * access by id, an injection into a service built later.
 *
 * Call {@see self::register()} on every `ContainerBuilder` that backs facades,
 * before it compiles: `ContainerFactory::build()` does, and a host that builds
 * its own container does it too.
 *
 * @see https://laravel.com/docs/facades#facade-class-reference Laravel's swap(), the model
 *
 * @api
 */
final readonly class FacadeSwapPass implements CompilerPassInterface
{
    /** The tag that marks a definition as a facade accessor. */
    public const string TAG = 'middag.facade_accessor';

    /** The pass priority in TYPE_BEFORE_OPTIMIZATION: after the module passes (0), which may tag or replace an accessor, before HostVisibilityPass (-16). */
    public const int PRIORITY = -8;

    /** The id of the swap registry service. */
    public const string REGISTRY_ID = 'middag.facade_swaps';

    /** The prefix of the private id an accessor definition moves to. */
    public const string INNER_PREFIX = '.middag.facade.inner.';

    /**
     * The container parameter that names the component's facade base. When it is
     * set, every facade class given to the pass must be on that base's slot,
     * and the build refuses one on the default slot or on another component's.
     * `ContainerFactory::build()` sets it from its `$facadeBase`; the host that
     * builds its own container sets it. Without it the pass checks no slot.
     */
    public const string FACADE_BASE_PARAMETER = 'middag.facade_base';

    /**
     * @param list<class-string<FacadeInterface>> $facades
     */
    public function __construct(
        private array $facades = [],
    ) {}

    /**
     * Register the swap registry and this pass on `$container`, before it compiles.
     *
     * @param list<class-string<FacadeInterface>> $facades the facades whose accessors become swappable
     */
    public static function register(ContainerBuilder $container, array $facades = []): void
    {
        // After the module passes (0), so a module may tag or replace an
        // accessor first; later passes read an accessor with findDefinition().
        $container->addCompilerPass(new self($facades), PassConfig::TYPE_BEFORE_OPTIMIZATION, self::PRIORITY);
        $container->addCompilerPass(new HostVisibilityPass(), PassConfig::TYPE_BEFORE_OPTIMIZATION, HostVisibilityPass::PRIORITY);
    }

    public function process(ContainerBuilder $container): void
    {
        if ($container->hasParameter(self::FACADE_BASE_PARAMETER)) {
            $this->refuseForeignSlots($this->facadeBase($container->getParameter(self::FACADE_BASE_PARAMETER)));
        }

        $ids = [];

        foreach ($this->facades as $facade) {
            $ids[] = $facade::getFacadeAccessor();
        }

        foreach (array_keys($container->findTaggedServiceIds(self::TAG)) as $id) {
            $ids[] = $id;
        }

        $accessors = [];

        foreach (array_values(array_unique($ids)) as $id) {
            if (!$container->has($id)) {
                throw new LogicException(sprintf(
                    'The facade accessor "%s" names no service: register the service, or remove its facade from %s::register().',
                    $id,
                    self::class,
                ));
            }

            $definition = $container->findDefinition($id);

            if ($definition->isSynthetic()) {
                throw new LogicException(sprintf(
                    'The facade accessor "%s" is a synthetic service, and a synthetic service cannot be a facade accessor: it is set after the compile and cannot be decorated. Register it as a definition, or use another id as the accessor.',
                    $id,
                ));
            }

            if (!$container->hasAlias($id)) {
                // The decorator always decorates an alias: the real service,
                // with all its tags (kernel.reset included), stays on a
                // definition of its own.
                $inner = self::INNER_PREFIX . $id;
                $public = $definition->isPublic();
                $definition->setPublic(false);
                $container->setDefinition($inner, $definition);
                $container->removeDefinition($id);
                $container->setAlias($id, $inner)->setPublic($public);
            }

            // HostVisibilityPass publishes the accessor from this tag: one tag
            // per accessor, so two accessors of one service are both kept.
            $tags = array_values(array_filter(
                $definition->getTag(self::TAG),
                // A tag this pass wrote is an array of attributes; anything else
                // is not one of ours and is dropped with the rest.
                static fn (mixed $attributes): bool => is_array($attributes) && isset($attributes['accessor']) && $attributes['accessor'] !== $id,
            ));
            $definition->clearTag(self::TAG);

            foreach ([...$tags, ['accessor' => $id]] as $attributes) {
                $definition->addTag(self::TAG, $attributes);
            }

            $class = $definition->getClass() ?? $id;

            $container->register($id . '.swappable', $class)
                ->setDecoratedService($id, null, \PHP_INT_MIN)
                ->setShared(false)
                ->setFactory([new Reference(self::REGISTRY_ID), 'resolve'])
                ->setArguments([$id, new ServiceClosureArgument(new Reference('.inner'))]);

            $accessors[$id] = class_exists($id) || interface_exists($id) ? $id : null;
        }

        $container->register(self::REGISTRY_ID, FacadeSwapRegistry::class)
            ->setArguments([$accessors])
            ->addTag(HostVisibilityPass::HOST_ENTRY_TAG);
    }

    /**
     * The facade base the parameter names, checked.
     *
     * @return class-string<AbstractFacade>
     *
     * @throws LogicException when the value is not an existing facade class whose slot is the class itself
     */
    private function facadeBase(mixed $value): string
    {
        if (!\is_string($value) || !is_a($value, AbstractFacade::class, true) || AbstractFacade::slotOf($value) !== $value) {
            throw new LogicException(\sprintf(
                'The parameter "%s" must name an existing class that extends %s and declares its own facadeSlot(), which returns the class itself; it is %s.',
                self::FACADE_BASE_PARAMETER,
                AbstractFacade::class,
                \is_string($value) ? '[' . $value . ']' : get_debug_type($value),
            ));
        }

        return $value;
    }

    /**
     * Refuse every facade class whose slot is not the component's facade base:
     * the default slot or another component's.
     *
     * @param class-string<AbstractFacade> $facadeBase
     *
     * @throws LogicException naming the component's facade base, the class and the slot of the class
     */
    private function refuseForeignSlots(string $facadeBase): void
    {
        foreach ($this->facades as $class) {
            $slot = AbstractFacade::slotOf($class);

            if ($slot === $facadeBase) {
                continue;
            }

            throw new LogicException(\sprintf(
                "The component with the facade base [%s] has the facade [%s] on %s, not on the component's slot [%s]; declare it in the component's slot%s.",
                $facadeBase,
                $class,
                $slot === AbstractFacade::class
                    ? 'the default slot ' . AbstractFacade::class . ', which is for the standalone runtime only'
                    : 'the slot [' . $slot . ']',
                $facadeBase,
                $class === HookFacade::class ? ' with a subclass of ' . HookFacade::class : '',
            ));
        }
    }
}
