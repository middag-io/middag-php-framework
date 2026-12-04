<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Bus\DependencyInjection;

use LogicException;
use Middag\Framework\Bus\Contract\CommandInterface;
use ReflectionMethod;
use Reflector;
use Symfony\Component\DependencyInjection\ChildDefinition;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\Messenger\Attribute\AsMessage;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\Handler\BatchHandlerInterface;
use Symfony\Component\Messenger\Transport\TransportFactoryInterface;
use Symfony\Component\Scheduler\Attribute\AsCronTask;
use Symfony\Component\Scheduler\Attribute\AsPeriodicTask;
use Symfony\Component\Scheduler\Attribute\AsSchedule;

/**
 * The autoconfiguration FrameworkBundle adds for Messenger and the Scheduler,
 * registered on any `ContainerBuilder` (FW-008).
 *
 * | Marker | Effect |
 * |---|---|
 * | `#[AsMessageHandler]` on a class or method | tag `messenger.message_handler`; `fromTransport` becomes `from_transport`; a method-level attribute that also sets `method` throws `LogicException` |
 * | `BatchHandlerInterface` | tag `messenger.message_handler` |
 * | `TransportFactoryInterface` | tag `messenger.transport_factory` |
 * | `#[AsMessage]` on a class | tags `container.excluded` and `messenger.message` with `transports` (and `serializedTypeName` where the installed `AsMessage` has it) |
 * | `CommandInterface` | tag `container.excluded` |
 * | `#[AsSchedule]` | tag `scheduler.schedule_provider` with `name` |
 * | `#[AsCronTask]`, `#[AsPeriodicTask]` | tag `scheduler.task` with the attribute properties and `trigger` |
 *
 * The `messenger.message` tag is the framework's own on both supported lines:
 * 7.4 FrameworkBundle only tags `container.excluded`, and
 * {@see MessageRoutingPass} reads the transports from it.
 *
 * `MessengerDefinitions::register()` calls it.
 *
 * @api
 */
final class MessengerAutoconfiguration
{
    public const string HANDLER_TAG = 'messenger.message_handler';

    public const string MESSAGE_TAG = 'messenger.message';

    public const string TRANSPORT_FACTORY_TAG = 'messenger.transport_factory';

    public const string EXCLUDED_TAG = 'container.excluded';

    public static function register(ContainerBuilder $container): void
    {
        $container->registerForAutoconfiguration(BatchHandlerInterface::class)
            ->addTag(self::HANDLER_TAG);
        $container->registerForAutoconfiguration(TransportFactoryInterface::class)
            ->addTag(self::TRANSPORT_FACTORY_TAG);
        $container->registerForAutoconfiguration(CommandInterface::class)
            ->addTag(self::EXCLUDED_TAG, ['source' => "because it's a command"]);

        $container->registerAttributeForAutoconfiguration(
            AsMessageHandler::class,
            static function (ChildDefinition $definition, AsMessageHandler $attribute, Reflector $reflector): void {
                $tagAttributes = get_object_vars($attribute);
                $tagAttributes['from_transport'] = $tagAttributes['fromTransport'];
                unset($tagAttributes['fromTransport']);

                if ($reflector instanceof ReflectionMethod) {
                    if (isset($tagAttributes['method'])) {
                        throw new LogicException(sprintf('AsMessageHandler attribute cannot declare a method on "%s::%s()".', $reflector->class, $reflector->name));
                    }

                    $tagAttributes['method'] = $reflector->getName();
                }

                $definition->addTag(self::HANDLER_TAG, $tagAttributes);
            },
        );

        $container->registerAttributeForAutoconfiguration(
            AsMessage::class,
            static function (ChildDefinition $definition, AsMessage $attribute): void {
                $tagAttributes = ['transports' => array_values((array) $attribute->transport)];

                if (property_exists($attribute, 'serializedTypeName')) {
                    $tagAttributes['serializedTypeName'] = $attribute->serializedTypeName;
                }

                $definition->addTag(self::EXCLUDED_TAG, ['source' => "because it's a messenger message"]);
                $definition->addTag(self::MESSAGE_TAG, $tagAttributes);
            },
        );

        $container->registerAttributeForAutoconfiguration(
            AsSchedule::class,
            static function (ChildDefinition $definition, AsSchedule $attribute): void {
                $definition->addTag('scheduler.schedule_provider', ['name' => $attribute->name]);
            },
        );

        foreach ([AsPeriodicTask::class, AsCronTask::class] as $taskAttributeClass) {
            $container->registerAttributeForAutoconfiguration(
                $taskAttributeClass,
                static function (ChildDefinition $definition, AsCronTask|AsPeriodicTask $attribute, Reflector $reflector): void {
                    $tagAttributes = get_object_vars($attribute) + [
                        'trigger' => $attribute instanceof AsPeriodicTask ? 'every' : 'cron',
                    ];

                    if ($reflector instanceof ReflectionMethod) {
                        if (isset($tagAttributes['method'])) {
                            throw new LogicException(sprintf('"%s" attribute cannot declare a method on "%s::%s()".', $attribute::class, $reflector->class, $reflector->name));
                        }

                        $tagAttributes['method'] = $reflector->getName();
                    }

                    $definition->addTag('scheduler.task', $tagAttributes);
                },
            );
        }
    }
}
