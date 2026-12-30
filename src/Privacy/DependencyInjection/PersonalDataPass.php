<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Privacy\DependencyInjection;

use Middag\Framework\Kernel\Container\HostVisibilityPass;
use Middag\Framework\Privacy\Contract\PersonalDataPlaceInterface;
use Middag\Framework\Privacy\PersonalData;
use Middag\Framework\Privacy\StoredMessagesPlace;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Argument\ServiceLocatorArgument;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\Compiler\PassConfig;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\DependencyInjection\Exception\LogicException;
use Symfony\Component\DependencyInjection\Reference;

/**
 * Gives {@see PersonalData} the services tagged
 * {@see PersonalData::PLACE_TAG}, by the name each one declares, and refuses a
 * name that is not a code or that two services share. No place is built.
 *
 * It runs after autoconfiguration (100) and the passes of the modules (11 to
 * 99), which add the tag.
 *
 * @internal
 */
final class PersonalDataPass implements CompilerPassInterface
{
    public static function register(ContainerBuilder $container): void
    {
        $container->registerForAutoconfiguration(PersonalDataPlaceInterface::class)->addTag(PersonalData::PLACE_TAG);
        $container->register(PersonalData::class, PersonalData::class)
            ->setArguments([new ServiceLocatorArgument([]), new Reference(LoggerInterface::class, ContainerInterface::NULL_ON_INVALID_REFERENCE)])
            // The privacy tool of a host reads it by id.
            ->addTag(HostVisibilityPass::HOST_ENTRY_TAG);
        $container->addCompilerPass(new self(), PassConfig::TYPE_BEFORE_OPTIMIZATION);
    }

    public function process(ContainerBuilder $container): void
    {
        $places = [];
        $ids = array_keys($container->findTaggedServiceIds(PersonalData::PLACE_TAG));

        // The one of the library comes last, and gives way to a place of the application with its name.
        foreach ([...array_diff($ids, [StoredMessagesPlace::class]), ...array_intersect($ids, [StoredMessagesPlace::class])] as $id) {
            $definition = $container->getDefinition($id);

            if ($definition->isAbstract()) {
                continue;
            }

            $class = $container->getParameterBag()->resolveValue($definition->getClass() ?? $id);

            if (!\is_string($class) || !is_subclass_of($class, PersonalDataPlaceInterface::class)) {
                throw new LogicException(\sprintf('The service "%s" is tagged "%s", and its class does not implement %s.', $id, PersonalData::PLACE_TAG, PersonalDataPlaceInterface::class));
            }

            $name = $class::name();

            if (preg_match('/^[a-z][a-z0-9._-]*$/D', $name) !== 1) {
                throw new LogicException(\sprintf('The place of personal data "%s" has the name "%s". A name starts with a lower-case letter and has only lower-case letters, digits, ".", "_" and "-".', $id, $name));
            }

            if (isset($places[$name]) && $id === StoredMessagesPlace::class) {
                continue;
            }

            if (isset($places[$name])) {
                throw new LogicException(\sprintf('The places of personal data "%s" and "%s" have the same name, "%s".', $places[$name], $id, $name));
            }

            $places[$name] = new Reference($id);
        }

        $container->getDefinition(PersonalData::class)->setArgument(0, new ServiceLocatorArgument($places));
    }
}
