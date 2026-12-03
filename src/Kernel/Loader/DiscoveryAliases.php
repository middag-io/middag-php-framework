<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Kernel\Loader;

use Middag\Framework\Kernel\ServiceProvider;
use ReflectionAttribute;
use ReflectionClass;
use Symfony\Component\DependencyInjection\Alias;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Exception\LogicException;

/**
 * Collects the aliases a discovery pass may create and applies them once the
 * whole pass is done, following Symfony's `FileLoader`:
 *
 * - an interface is aliased to its implementation only when exactly one
 *   discovered class implements it; an interface with several
 *   implementations gets no alias, so no "last scanned file wins";
 * - a class's every project interface counts, not only a class with a single
 *   interface;
 * - an id already in the container (a host binding or a framework default)
 *   is never replaced by an automatic alias;
 * - `#[AsAlias]` declares an alias explicitly, with Symfony's rules (the id
 *   defaults to the single interface the class implements; the same alias
 *   twice is an error; `when` filters by environment). It replaces a
 *   framework default but never an id the host registered before discovery.
 *
 * Used by {@see ServiceProvider}.
 *
 * @internal
 */
final class DiscoveryAliases
{
    /** @var array<string, list<string>> interface => implementing classes, in scan order */
    private array $implementers = [];

    /** @var array<string, array{class: string, public: bool}> alias id => target */
    private array $declared = [];

    /**
     * @param array<string, true> $hostIds ids the host registered before discovery
     */
    public function __construct(private readonly array $hostIds) {}

    public static function fromContainer(ContainerBuilder $container): self
    {
        $ids = array_merge(array_keys($container->getDefinitions()), array_keys($container->getAliases()));

        return new self(array_fill_keys($ids, true));
    }

    /**
     * @param ReflectionClass<object> $class
     * @param list<string>            $projectInterfaces the class's interfaces under the project namespace
     */
    public function collect(ReflectionClass $class, array $projectInterfaces, string $environment): void
    {
        $className = $class->getName();

        foreach ($projectInterfaces as $interface) {
            if (!in_array($className, $this->implementers[$interface] ?? [], true)) {
                $this->implementers[$interface][] = $className;
            }
        }

        $interfaces = $class->getInterfaceNames();
        $defaultAlias = count($interfaces) === 1 ? $interfaces[0] : null;

        foreach ($class->getAttributes(AsAlias::class, ReflectionAttribute::IS_INSTANCEOF) as $attribute) {
            $asAlias = $attribute->newInstance();
            $alias = $asAlias->id ?? $defaultAlias;

            if ($alias === null) {
                throw new LogicException(sprintf('Alias cannot be automatically determined for class "%s". If you have used the #[AsAlias] attribute with a class implementing multiple interfaces, add the interface you want to alias to the first parameter of #[AsAlias].', $className));
            }

            if (!$this->appliesIn($asAlias, $environment)) {
                continue;
            }

            if (isset($this->declared[$alias])) {
                throw new LogicException(sprintf('The "%s" alias has already been defined with the #[AsAlias] attribute in "%s".', $alias, $this->declared[$alias]['class']));
            }

            $this->declared[$alias] = ['class' => $className, 'public' => $asAlias->public];
        }
    }

    public function apply(ContainerBuilder $container): void
    {
        foreach ($this->declared as $alias => $target) {
            if (isset($this->hostIds[$alias])) {
                continue;
            }

            $container->setAlias($alias, new Alias($target['class'], $target['public']));
        }

        foreach ($this->implementers as $interface => $classes) {
            if (count($classes) !== 1 || isset($this->declared[$interface]) || $container->has($interface)) {
                continue;
            }

            $container->setAlias($interface, $classes[0])->setPublic(true);
        }

        $this->implementers = [];
        $this->declared = [];
    }

    private function appliesIn(AsAlias $asAlias, string $environment): bool
    {
        if ($asAlias->when === []) {
            return true;
        }

        foreach ($asAlias->when as $named) {
            if (DiscoveryConditions::matches($named, $environment)) {
                return true;
            }
        }

        return false;
    }
}
