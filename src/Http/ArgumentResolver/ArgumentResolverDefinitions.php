<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Http\ArgumentResolver;

use Middag\Framework\Http\Contract\ControllerInterface;
use Middag\Framework\Http\Contract\FormRequestInterface;
use Middag\Framework\Http\HttpKernelFactory;
use Middag\Framework\Http\Serializer\RequestSerializerDefinitions;
use Middag\Framework\Kernel\Container\ControllerLocatorPass;
use Middag\Framework\Kernel\Container\TaggedLocatorPass;
use Middag\Framework\Shared\Contract\InputTimeZoneProviderInterface;
use Middag\Framework\Shared\Date\InputZoneClock;
use Middag\Framework\Translation\Resolver\ViolationKeyMap;
use Middag\Ui\Form\Contract\FormInterface;
use Reflector;
use Symfony\Component\DependencyInjection\Argument\AbstractArgument;
use Symfony\Component\DependencyInjection\ChildDefinition;
use Symfony\Component\DependencyInjection\Compiler\PassConfig;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\HttpKernel\Attribute\AsTargetedValueResolver;
use Symfony\Component\HttpKernel\Controller\ArgumentResolver;
use Symfony\Component\HttpKernel\Controller\ArgumentResolver\BackedEnumValueResolver;
use Symfony\Component\HttpKernel\Controller\ArgumentResolver\DateTimeValueResolver;
use Symfony\Component\HttpKernel\Controller\ArgumentResolver\DefaultValueResolver;
use Symfony\Component\HttpKernel\Controller\ArgumentResolver\NotTaggedControllerValueResolver;
use Symfony\Component\HttpKernel\Controller\ArgumentResolver\QueryParameterValueResolver;
use Symfony\Component\HttpKernel\Controller\ArgumentResolver\RequestHeaderValueResolver;
use Symfony\Component\HttpKernel\Controller\ArgumentResolver\RequestPayloadValueResolver;
use Symfony\Component\HttpKernel\Controller\ArgumentResolver\RequestValueResolver;
use Symfony\Component\HttpKernel\Controller\ArgumentResolver\ServiceValueResolver;
use Symfony\Component\HttpKernel\Controller\ArgumentResolver\SessionValueResolver;
use Symfony\Component\HttpKernel\Controller\ArgumentResolver\UidValueResolver;
use Symfony\Component\HttpKernel\Controller\ArgumentResolver\VariadicValueResolver;
use Symfony\Component\HttpKernel\Controller\ValueResolverInterface;
use Symfony\Component\HttpKernel\ControllerMetadata\ArgumentMetadataFactory;
use Symfony\Component\HttpKernel\DependencyInjection\ControllerArgumentValueResolverPass;
use Symfony\Component\HttpKernel\DependencyInjection\RegisterControllerArgumentLocatorsPass;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Registers the argument resolution services of the HTTP kernel in a container
 * builder: the Symfony `ArgumentResolver`, its metadata factory, the value
 * resolver list with the tags and priorities of the framework, the targeted
 * resolvers, and the autoconfiguration that makes a controller a tagged service.
 *
 * | Priority | Resolver |
 * |---|---|
 * | 120 | `RequestValueResolver`, `SessionValueResolver` |
 * | 110 | {@see InertiaValueResolver}, {@see FormRequestValueResolver}, {@see FormValueResolver} |
 * | 100 | `BackedEnumValueResolver`, `UidValueResolver`, {@see RouteDateValueResolver} (Symfony's `DateTimeValueResolver` inside), then {@see RouteScalarValueResolver} |
 * | 0 | resolvers a component adds |
 * | -50 | `ServiceValueResolver` |
 * | -100 | `DefaultValueResolver` |
 * | -150 | `VariadicValueResolver` |
 * | -200 | `NotTaggedControllerValueResolver` (in every environment) |
 * | -250 | {@see UnresolvableClosureArgumentValueResolver} |
 *
 * The targeted resolvers (`controller.targeted_value_resolver`, picked by an
 * attribute) are `RequestPayloadValueResolver`, which is also a
 * `kernel.event_subscriber` and reads `middag.request_serializer` and
 * `validator` (no translator), `QueryParameterValueResolver`, and
 * `RequestHeaderValueResolver` when the installed Symfony has it.
 *
 * Symfony's own attribute resolver is not registered:
 * {@see RouteScalarValueResolver} takes its place on both lines.
 *
 * {@see self::register()} adds definitions and autoconfiguration;
 * {@see self::registerPasses()} adds the compiler passes that fill them in.
 * The `kernel.debug` parameter must exist when the passes run.
 *
 * @internal
 */
final class ArgumentResolverDefinitions
{
    public const string ARGUMENT_RESOLVER = 'argument_resolver';

    public const string METADATA_FACTORY = 'argument_metadata_factory';

    public const string FORM_LOCATOR = 'middag.form_locator';

    public const string FORM_REQUEST_LOCATOR = 'middag.form_request_locator';

    public const string INERTIA_LOCATOR = 'middag.inertia_entry_locator';

    private const string TAG_RESOLVER = 'controller.argument_value_resolver';

    private const string TAG_TARGETED = 'controller.targeted_value_resolver';

    private const string TAG_CONTROLLER = 'controller.service_arguments';

    public static function register(ContainerBuilder $container): void
    {
        RequestSerializerDefinitions::register($container);
        HttpKernelFactory::registerViolationKeyMap($container);

        $container->register(self::METADATA_FACTORY, ArgumentMetadataFactory::class);

        $container->register(self::ARGUMENT_RESOLVER, ArgumentResolver::class)->setArguments([
            new Reference(self::METADATA_FACTORY),
            new AbstractArgument('argument value resolvers, set by ControllerArgumentValueResolverPass'),
            new AbstractArgument('targeted value resolvers, set by ControllerArgumentValueResolverPass'),
        ]);

        self::registerResolver($container, 'argument_resolver.request', RequestValueResolver::class, 120);
        self::registerResolver($container, 'argument_resolver.session', SessionValueResolver::class, 120);

        self::registerResolver($container, 'argument_resolver.inertia', InertiaValueResolver::class, 110, [new Reference(self::INERTIA_LOCATOR)]);
        self::registerResolver($container, 'argument_resolver.form_request', FormRequestValueResolver::class, 110, [new Reference(self::FORM_REQUEST_LOCATOR), new Reference(ViolationKeyMap::class), new Reference('validator', ContainerBuilder::NULL_ON_INVALID_REFERENCE), new Reference(TranslatorInterface::class, ContainerBuilder::NULL_ON_INVALID_REFERENCE)]);
        self::registerResolver($container, 'argument_resolver.form', FormValueResolver::class, 110, [new Reference(self::FORM_LOCATOR)]);

        self::registerResolver($container, 'argument_resolver.backed_enum_resolver', BackedEnumValueResolver::class, 100);
        self::registerResolver($container, 'argument_resolver.uid', UidValueResolver::class, 100);
        // Symfony's resolver reads a date without an offset in the zone of its clock.
        $timeZones = new Reference(InputTimeZoneProviderInterface::class, ContainerBuilder::NULL_ON_INVALID_REFERENCE);
        $dates = new Definition(DateTimeValueResolver::class, [
            new Definition(InputZoneClock::class, [new Reference('clock', ContainerBuilder::NULL_ON_INVALID_REFERENCE), $timeZones]),
        ]);
        // It keeps the name of Symfony's, which `#[MapDateTime]` pins.
        $container->register('argument_resolver.datetime', RouteDateValueResolver::class)
            ->setArguments([$dates, $timeZones])
            ->addTag(self::TAG_RESOLVER, ['priority' => 100, 'name' => DateTimeValueResolver::class]);
        // Registered after the three above: the same priority keeps registration order.
        self::registerResolver($container, 'argument_resolver.route_scalar', RouteScalarValueResolver::class, 100);

        // The argument locator of the controllers is set by RegisterControllerArgumentLocatorsPass.
        $locatorPlaceholder = new AbstractArgument('controller argument locator, set by RegisterControllerArgumentLocatorsPass');
        self::registerResolver($container, 'argument_resolver.service', ServiceValueResolver::class, -50, [$locatorPlaceholder]);
        self::registerResolver($container, 'argument_resolver.default', DefaultValueResolver::class, -100);
        self::registerResolver($container, 'argument_resolver.variadic', VariadicValueResolver::class, -150);
        self::registerResolver($container, 'argument_resolver.not_tagged_controller', NotTaggedControllerValueResolver::class, -200, [$locatorPlaceholder]);
        self::registerResolver($container, 'argument_resolver.unresolvable_closure', UnresolvableClosureArgumentValueResolver::class, -250);

        $container->register('argument_resolver.request_payload', RequestPayloadValueResolver::class)
            ->setArguments([
                new Reference(RequestSerializerDefinitions::SERIALIZER_ID),
                new Reference(RequestSerializerDefinitions::MAPPED_INPUT_VALIDATOR_ID),
                null,
            ])
            ->addTag(self::TAG_TARGETED, ['name' => RequestPayloadValueResolver::class])
            ->addTag('kernel.event_subscriber');

        $container->register('argument_resolver.query_parameter_value_resolver', QueryParameterValueResolver::class)
            ->addTag(self::TAG_TARGETED, ['name' => QueryParameterValueResolver::class]);

        if (class_exists(RequestHeaderValueResolver::class)) {
            $container->register('argument_resolver.header_value_resolver', RequestHeaderValueResolver::class)
                ->addTag(self::TAG_TARGETED, ['name' => RequestHeaderValueResolver::class]);
        }

        self::autoconfigure($container);
    }

    /**
     * Adds the compiler passes that complete what {@see self::register()} defines:
     * one locator per tag for the own resolvers, the controller locator, and
     * Symfony's passes that build the argument locator and sort the resolvers.
     * All run in `PassConfig::TYPE_BEFORE_OPTIMIZATION`.
     */
    public static function registerPasses(ContainerBuilder $container): void
    {
        $container->addCompilerPass(new TaggedLocatorPass(FormValueResolver::TAG, self::FORM_LOCATOR), PassConfig::TYPE_BEFORE_OPTIMIZATION);
        $container->addCompilerPass(new TaggedLocatorPass(FormRequestValueResolver::TAG, self::FORM_REQUEST_LOCATOR), PassConfig::TYPE_BEFORE_OPTIMIZATION);
        $container->addCompilerPass(new TaggedLocatorPass(InertiaValueResolver::TAG, self::INERTIA_LOCATOR), PassConfig::TYPE_BEFORE_OPTIMIZATION);
        $container->addCompilerPass(new ControllerLocatorPass(), PassConfig::TYPE_BEFORE_OPTIMIZATION);
        $container->addCompilerPass(new RegisterControllerArgumentLocatorsPass(), PassConfig::TYPE_BEFORE_OPTIMIZATION);
        $container->addCompilerPass(new ControllerArgumentValueResolverPass(), PassConfig::TYPE_BEFORE_OPTIMIZATION);
    }

    /**
     * @param list<mixed> $arguments
     */
    private static function registerResolver(ContainerBuilder $container, string $id, string $class, int $priority, array $arguments = []): void
    {
        $container->register($id, $class)
            ->setArguments($arguments)
            ->addTag(self::TAG_RESOLVER, ['priority' => $priority, 'name' => $class]);
    }

    private static function autoconfigure(ContainerBuilder $container): void
    {
        $container->registerForAutoconfiguration(FormInterface::class)
            ->addTag(FormValueResolver::TAG)
            ->setShared(false);
        $container->registerForAutoconfiguration(FormRequestInterface::class)
            ->addTag(FormRequestValueResolver::TAG)
            ->setShared(false);
        $container->registerForAutoconfiguration(ValueResolverInterface::class)
            ->addTag(self::TAG_RESOLVER);
        $container->registerForAutoconfiguration(ControllerInterface::class)
            ->addTag(self::TAG_CONTROLLER);

        $container->registerAttributeForAutoconfiguration(
            AsController::class,
            static function (ChildDefinition $definition, AsController $attribute): void {
                $definition->addTag(self::TAG_CONTROLLER);
            },
        );
        // As FrameworkBundle: a resolver with #[AsTargetedValueResolver] runs
        // only for an argument that names it with #[ValueResolver], never as a
        // generic resolver.
        $container->registerAttributeForAutoconfiguration(
            AsTargetedValueResolver::class,
            static function (ChildDefinition $definition, AsTargetedValueResolver $attribute): void {
                $definition->addTag(self::TAG_TARGETED, null !== $attribute->name ? ['name' => $attribute->name] : []);
            },
        );
        // The third parameter makes the callable run for a #[Route] on a
        // method too (FrameworkBundle types it ReflectionClass|ReflectionMethod;
        // Reflector is the type the container's signature declares, and
        // #[Route] targets only classes and methods): a class with #[Route]
        // only on its methods is a controller service.
        $container->registerAttributeForAutoconfiguration(
            Route::class,
            static function (ChildDefinition $definition, Route $attribute, Reflector $reflector): void {
                $definition->addTag(self::TAG_CONTROLLER)->addTag('routing.controller');
            },
        );
    }
}
