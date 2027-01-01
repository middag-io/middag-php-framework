<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Kernel\Container;

use Closure;
use LogicException;
use Symfony\Component\DependencyInjection\Argument\ServiceClosureArgument;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Reference;
use WeakReference;

/**
 * A service that the logger asks for at the first line that needs it.
 *
 * A service closure alone holds the container, so whoever kept a logger kept a whole
 * container that was discarded. Here only the container holds that closure, and the
 * logger gets one that reaches it by a weak reference.
 *
 * @internal
 */
final readonly class LateService
{
    /**
     * @param Closure(): object $service
     */
    public function __construct(private Closure $service) {}

    /**
     * Registers what the container holds, and returns the argument for who asks.
     *
     * @param string $id the id of what the container holds; a second call with it replaces the first
     */
    public static function argument(ContainerBuilder $container, string $id, Reference $service): Definition
    {
        // A host entry, which is public: Symfony writes a private service of one user
        // inside that user, and then nothing would hold it.
        $container->register($id, self::class)
            ->setArguments([new ServiceClosureArgument($service)])
            ->addTag(HostVisibilityPass::HOST_ENTRY_TAG);

        return (new Definition(Closure::class))
            ->setFactory([self::class, 'weakly'])
            ->setArguments([new Reference($id)]);
    }

    /**
     * @return Closure(): object throws a `LogicException` when the container is gone
     */
    public static function weakly(self $late): Closure
    {
        $reference = WeakReference::create($late);

        return static function () use ($reference): object {
            $late = $reference->get();

            return $late instanceof self ? ($late->service)() : throw new LogicException('The container of this service was discarded.');
        };
    }
}
