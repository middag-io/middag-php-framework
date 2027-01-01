<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Runtime\Internal;

use Middag\Framework\Form\EntitySourceRegistry;
use Middag\Framework\Http\Contract\CapabilitySourceInterface;
use Middag\Framework\Kernel\Contract\HostComponentContextInterface;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\DependencyInjection\Reference;

/**
 * Defines each port the standalone composition has no default for, and that
 * neither the project nor a module bound, as a service that carries an
 * error. Symfony's `DefinitionErrorExceptionPass` fails the compile with that
 * error only when a service that stays in the container uses it, so an
 * unused port costs nothing and a used one names itself and the way out. A
 * service that takes the port only when it is bound (a null-on-invalid
 * reference) gets null, and is not a use.
 *
 * It runs after the modules' passes, so a binding made by a module's
 * `build()` or pass wins.
 *
 * @internal
 */
final class UnboundPortPass implements CompilerPassInterface
{
    /** Below the module window (11 to 99) and the framework's own passes. */
    public const int PRIORITY = -64;

    /**
     * The ports without a standalone default: port => what needs it.
     *
     * @var array<class-string, string>
     */
    public const array PORTS = [
        HostComponentContextInterface::class => 'the component identity the consumer injects (FW-015)',
        EntitySourceRegistry::class => 'the entity sources of autocomplete and picker fields',
        CapabilitySourceInterface::class => 'the capabilities of a person, which the session capability checker reads',
    ];

    public function process(ContainerBuilder $container): void
    {
        foreach (self::PORTS as $port => $feature) {
            if ($container->has($port)) {
                continue;
            }

            $this->dropOptionalReferences($container, $port);
            $container->register($port, $port)->addError(self::message($port, $feature));
        }
    }

    public static function message(string $port, string $feature): string
    {
        return sprintf(
            'The standalone composition has no default %1$s, %2$s. Bind %1$s in config/services.php or in a module, or disable the service that needs it.',
            $port,
            $feature,
        );
    }

    /**
     * Symfony counts a null-on-invalid reference to a definition with an error
     * as a use of it, because the definition exists.
     */
    private function dropOptionalReferences(ContainerBuilder $container, string $port): void
    {
        foreach ($container->getDefinitions() as $definition) {
            foreach ($definition->getArguments() as $index => $argument) {
                if ($argument instanceof Reference && (string) $argument === $port && $argument->getInvalidBehavior() === ContainerInterface::NULL_ON_INVALID_REFERENCE) {
                    $definition->setArgument($index, null);
                }
            }
        }
    }
}
