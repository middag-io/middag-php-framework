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

use Middag\Framework\Shared\Util\Environment;
use Symfony\Component\DependencyInjection\Argument\ServiceClosureArgument;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\Compiler\PassConfig;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\DependencyInjection\ServiceLocator;

/**
 * The test-services locator, as Symfony's `test.service_container`: in the
 * `test` environment only, the container gets one public id,
 * {@see self::ID}, a service locator of the private services that survive
 * removal. A test reads a private service through it
 * (`$container->get(TestServiceContainerPass::ID)->get(Mailer::class)`)
 * without making the service public.
 *
 * It runs in two phases, as Symfony's `TestServiceContainerWeakRefPass` and
 * `TestServiceContainerRealRefPass` do:
 *
 *  1. in `TYPE_BEFORE_REMOVING` at -32, it lists every private definition and
 *     alias with a weak reference (`IGNORE_ON_UNINITIALIZED_REFERENCE`), which
 *     keeps no service alive, so the locator never changes which services the
 *     compile removes or inlines;
 *  2. in `TYPE_AFTER_REMOVING`, it keeps an entry only for an id that is still
 *     in the container, with a plain reference.
 *
 * A hidden id, one that starts with `.`, is left out, as Symfony leaves it
 * out. The id holds the semantics of Symfony's
 * `test.private_services_locator`, not of its `TestContainer`: `get()` reads
 * private services only, and there is no `set()` (FW-022 records the
 * exception).
 *
 * {@see KernelPasses::register()} adds it, from the framework, only when
 * {@see Environment::getEnvironment()} is `test`. A module may not register
 * it: its phases run outside the module pass window (11 to 99 in
 * `TYPE_BEFORE_OPTIMIZATION`), and the module loader refuses them.
 *
 * @api
 */
final readonly class TestServiceContainerPass implements CompilerPassInterface
{
    /** The public id of the locator; present in the `test` environment only. */
    public const string ID = 'test.service_container';

    /** The priority of the first phase in `TYPE_BEFORE_REMOVING`. */
    public const int PRIORITY = -32;

    private function __construct(
        private bool $keepSurvivors,
    ) {}

    /**
     * Adds both phases when `$environment` is `test`; any other environment
     * adds nothing.
     */
    public static function register(ContainerBuilder $container, string $environment): void
    {
        if ($environment !== Environment::ENV_TEST) {
            return;
        }

        $container->addCompilerPass(new self(false), PassConfig::TYPE_BEFORE_REMOVING, self::PRIORITY);
        $container->addCompilerPass(new self(true), PassConfig::TYPE_AFTER_REMOVING);
    }

    public function process(ContainerBuilder $container): void
    {
        if ($this->keepSurvivors) {
            $this->keepSurvivors($container);

            return;
        }

        $services = [];

        foreach ($container->getDefinitions() as $id => $definition) {
            if ($id !== self::ID && !$this->isHidden($id) && !$definition->isPublic() && !$definition->isAbstract() && $definition->getErrors() === []) {
                $services[$id] = new ServiceClosureArgument(new Reference($id, ContainerInterface::IGNORE_ON_UNINITIALIZED_REFERENCE));
            }
        }

        foreach ($container->getAliases() as $id => $alias) {
            if ($alias->isPublic() || $this->isHidden($id)) {
                continue;
            }

            // A private alias is dropped by the removing passes, so the entry
            // points at the definition the alias chain ends on.
            $target = (string) $alias;

            while ($container->hasAlias($target)) {
                $target = (string) $container->getAlias($target);
            }

            if ($container->hasDefinition($target) && !$container->getDefinition($target)->isAbstract()) {
                $services[$id] = new ServiceClosureArgument(new Reference($target, ContainerInterface::IGNORE_ON_UNINITIALIZED_REFERENCE));
            }
        }

        ksort($services);

        // The one public id this pass makes: it exists only in the test environment.
        $container->setDefinition(self::ID, (new Definition(ServiceLocator::class, [$services]))->setPublic(true));
    }

    /**
     * Whether `$id` is a hidden id (`.service_locator.*`, `.errored.*`, an
     * inner id), which Symfony's locator leaves out too.
     */
    private function isHidden(string $id): bool
    {
        return str_starts_with($id, '.');
    }

    private function keepSurvivors(ContainerBuilder $container): void
    {
        if (!$container->hasDefinition(self::ID)) {
            return;
        }

        $definition = $container->getDefinition(self::ID);
        $services = $definition->getArgument(0);
        $kept = [];

        foreach (\is_array($services) ? $services : [] as $id => $closure) {
            $reference = $closure instanceof ServiceClosureArgument ? ($closure->getValues()[0] ?? null) : null;

            // The removing passes rewrite references to a renamed id, so the
            // reference, not the key, names the service that is left.
            if (\is_string($id) && $reference instanceof Reference && $container->hasDefinition((string) $reference)) {
                $kept[$id] = new ServiceClosureArgument(new Reference((string) $reference));
            }
        }

        $definition->setArgument(0, $kept);
    }
}
