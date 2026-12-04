<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Http;

use Middag\Framework\Http\ArgumentResolver\ArgumentResolverDefinitions;
use Middag\Framework\Http\ArgumentResolver\InertiaValueResolver;
use Middag\Framework\Http\Console\RoutesAccessCommand;
use Middag\Framework\Http\Contract\AuthenticatorInterface;
use Middag\Framework\Http\Contract\CapabilityCheckerInterface;
use Middag\Framework\Http\Contract\ExceptionRendererInterface;
use Middag\Framework\Http\Contract\ResponseEmitterInterface;
use Middag\Framework\Http\Contract\RouteMiddlewareInterface;
use Middag\Framework\Http\Controller\LocatorControllerResolver;
use Middag\Framework\Http\DependencyInjection\AccessConfigurationPass;
use Middag\Framework\Http\EventListener\ControllerLifecycleListener;
use Middag\Framework\Http\EventListener\ControllerResultListener;
use Middag\Framework\Http\EventListener\CorsListener;
use Middag\Framework\Http\EventListener\DebugMarkListener;
use Middag\Framework\Http\EventListener\ExceptionRenderListener;
use Middag\Framework\Http\EventListener\InertiaResponseListener;
use Middag\Framework\Http\EventListener\RouteAccessListener;
use Middag\Framework\Http\EventListener\RouteMiddlewareListener;
use Middag\Framework\Http\EventListener\ValidationFailedListener;
use Middag\Framework\Http\EventListener\WrappedExceptionUnwrapListener;
use Middag\Framework\Http\Inertia\InertiaFactory;
use Middag\Framework\Http\Request\ValidationErrorBag;
use Middag\Framework\Http\Routing\ActionAttributeReader;
use Middag\Framework\Http\Routing\RedirectingUrlMatcher;
use Middag\Framework\Http\Routing\RequestContextHolder;
use Middag\Framework\Http\Security\AccessDefault;
use Middag\Framework\Http\Security\AccessGate;
use Middag\Framework\Http\Security\AccessRequirementReader;
use Middag\Framework\Http\Serializer\RequestSerializerDefinitions;
use Middag\Framework\Http\Session\FlashBag;
use Middag\Framework\Kernel\Container\ControllerLocatorPass;
use Middag\Framework\Kernel\Container\HostVisibilityPass;
use Middag\Framework\Kernel\Container\KernelPasses;
use Middag\Framework\Kernel\Container\RouteMiddlewareLocatorPass;
use Middag\Framework\Logging\Contract\SecretRedactorInterface;
use Middag\Framework\Logging\FailSafeLogger;
use Middag\Framework\Logging\RedactingLogger;
use Middag\Framework\Logging\Redactor\DefaultSecretRedactor;
use Middag\Framework\Translation\Contract\TranslatorInterface;
use Middag\Framework\Translation\FallbackTranslator;
use Psr\Log\LoggerInterface;
use ReflectionClass;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\ExpressionLanguage\ExpressionLanguage;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpKernel\Controller\ArgumentResolverInterface;
use Symfony\Component\HttpKernel\Controller\ControllerResolverInterface;
use Symfony\Component\HttpKernel\EventListener\CacheAttributeListener;
use Symfony\Component\HttpKernel\EventListener\ControllerAttributesListener;
use Symfony\Component\HttpKernel\EventListener\ErrorListener;
use Symfony\Component\HttpKernel\EventListener\LocaleListener;
use Symfony\Component\HttpKernel\EventListener\ResponseListener;
use Symfony\Component\HttpKernel\EventListener\RouterListener;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\HttpKernel;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\RouteCollection;

/**
 * Registers the services of the framework's HTTP kernel in a
 * `ContainerBuilder`, as FrameworkBundle wires them, and the framework's own
 * listeners of the event map.
 *
 * The kernel is Symfony's `HttpKernel`: the framework does not subclass it and
 * ships no kernel class of its own. What is the framework's is a listener or a
 * value resolver, registered here with the priorities of the event map. The
 * `#[AsEventListener]` attributes of the listener classes are the one source of
 * event, method and priority: this class reads them, so the container and the
 * attributes cannot drift.
 *
 * Call site: {@see KernelPasses::register()} calls it, once, last before the
 * compile, because the kernel needs the event dispatcher and the compiler passes
 * that call adds. A host that builds its own `ContainerBuilder` gets the kernel
 * with the call that gives it the passes; a builder that never calls
 * `KernelPasses::register()` has no kernel. This method also registers the
 * `argument_metadata_factory` and `argument_resolver` services through
 * {@see ArgumentResolverDefinitions}.
 * It reads the `kernel.debug` parameter (default `false`) and, when the host set
 * it before the call, `kernel.default_locale` and `middag.exceptions_mapping`.
 * The services it does not own and the host may bind first: `RouteCollection`,
 * `RequestContext`, an `ExceptionRendererInterface`, an
 * `AuthenticatorInterface`, a `CapabilityCheckerInterface`, a PSR-3 `LoggerInterface`, a
 * `ResponseEmitterInterface`. Each is guarded, so the host's binding wins.
 *
 * ```php
 * $request = $entryPoint->request();                // built once, by the composition entry point
 * $response = $container->get(HttpKernelInterface::class)->handle($request);
 * $container->get(ResponseEmitterInterface::class)->emit($response);
 * $container->get(HttpKernelInterface::class)->terminate($request, $response);
 * ```
 *
 * @api
 */
final readonly class HttpKernelFactory
{
    /** The id of the kernel service. */
    public const string KERNEL_ID = 'http_kernel';

    /** The id of the request stack service. */
    public const string REQUEST_STACK_ID = 'request_stack';

    /** The id of the controller resolver service. */
    public const string CONTROLLER_RESOLVER_ID = 'controller_resolver';

    /** The id of the URL matcher the router listener reads. */
    public const string URL_MATCHER_ID = 'middag.url_matcher';

    /** The id of the logger given to the error listener: redacting and fail-safe. */
    public const string ERROR_LOGGER_ID = 'middag.http.error_logger';

    /** The id of the shared reader of `#[Auth]` and `#[Middleware]`. */
    public const string ATTRIBUTE_READER_ID = 'middag.action_attribute_reader';

    /** The id of the access gate, the one function that decides login and capability. */
    public const string ACCESS_GATE_ID = 'middag.access_gate';

    /** The id of the `middag:routes:access` command, when `symfony/console` is installed. */
    public const string ROUTES_ACCESS_COMMAND_ID = 'middag.command.routes_access';

    /** The id of the reader of `#[Auth]`, the only code that reads it. */
    public const string ACCESS_READER_ID = 'middag.access_requirement_reader';

    /**
     * Log levels the framework fixes for Symfony's own HTTP exceptions; a host
     * entry of `middag.exceptions_mapping` for the same class wins.
     */
    private const array DEFAULT_LOG_LEVELS = [
        NotFoundHttpException::class => 'info',
        MethodNotAllowedHttpException::class => 'info',
        BadRequestHttpException::class => 'info',
        AccessDeniedHttpException::class => 'notice',
    ];

    private function __construct() {}

    /**
     * Registers the kernel services and the framework listeners. Idempotent:
     * a builder that already has `http_kernel` is left as it is.
     */
    public static function register(ContainerBuilder $container): void
    {
        if ($container->hasDefinition(self::KERNEL_ID)) {
            return;
        }

        if (!$container->hasParameter('kernel.debug')) {
            $container->setParameter('kernel.debug', false);
        }

        // ControllerLocatorPass fills it at compile time.
        if (!$container->hasParameter(ControllerLocatorPass::CLASSES_PARAMETER)) {
            $container->setParameter(ControllerLocatorPass::CLASSES_PARAMETER, []);
        }

        if (!$container->has('argument_resolver')) {
            ArgumentResolverDefinitions::register($container);
        }

        self::registerCollaborators($container);
        self::registerKernel($container);
        self::registerSymfonyListeners($container);
        self::registerFrameworkListeners($container);
        self::registerInertiaEntry($container);
        self::registerConsole($container);

        // A route middleware is found through the locator of this tag.
        $container->registerForAutoconfiguration(RouteMiddlewareInterface::class)
            ->addTag(RouteMiddlewareLocatorPass::TAG);
    }

    /**
     * @internal service factory of the validation error serializer
     */
    public static function validationErrorSerializer(?TranslatorInterface $translator): ValidationErrorSerializer
    {
        return new ValidationErrorSerializer($translator ?? new FallbackTranslator());
    }

    /**
     * The services the kernel reads that a host may have bound already.
     */
    private static function registerCollaborators(ContainerBuilder $container): void
    {
        if (!$container->has(RouteCollection::class)) {
            $container->register(RouteCollection::class, RouteCollection::class);
        }

        if (!$container->has(RequestContext::class)) {
            $container->register(RequestContext::class, RequestContext::class);
        }

        if (!$container->has(ExceptionRendererInterface::class)) {
            $container->register(ExceptionRendererInterface::class, DefaultExceptionRenderer::class)
                ->setArguments(['%kernel.debug%']);
        }

        if (!$container->has(ResponseEmitterInterface::class)) {
            $container->register(ResponseEmitterInterface::class, SapiResponseEmitter::class)
                ->addTag(HostVisibilityPass::HOST_ENTRY_TAG);
        }

        $container->register(self::ATTRIBUTE_READER_ID, ActionAttributeReader::class);

        $redactor = $container->has(SecretRedactorInterface::class)
            ? new Reference(SecretRedactorInterface::class)
            : new Definition(DefaultSecretRedactor::class);

        // Redaction first, then the fail-safe: a record never reaches the
        // host's logger with a secret, and a failing logger never replaces the
        // response. With no PSR-3 logger bound nothing is logged.
        $container->register(self::ERROR_LOGGER_ID, FailSafeLogger::class)
            ->setArguments([
                new Definition(RedactingLogger::class, [
                    new Reference(LoggerInterface::class, ContainerBuilder::NULL_ON_INVALID_REFERENCE),
                    $redactor,
                ]),
            ]);
    }

    private static function registerKernel(ContainerBuilder $container): void
    {
        $container->register(self::REQUEST_STACK_ID, RequestStack::class)
            ->setConfigurator([InertiaFactory::class, 'bindRequestStack'])
            ->addTag(HostVisibilityPass::HOST_ENTRY_TAG);
        $container->setAlias(RequestStack::class, self::REQUEST_STACK_ID)->setPublic(true);

        $container->register(self::CONTROLLER_RESOLVER_ID, LocatorControllerResolver::class)
            ->setArguments([new Reference(ControllerLocatorPass::LOCATOR_ID), null]);
        $container->setAlias(ControllerResolverInterface::class, self::CONTROLLER_RESOLVER_ID);
        $container->setAlias(ArgumentResolverInterface::class, ArgumentResolverDefinitions::ARGUMENT_RESOLVER);

        // handleAllThrowables: a \Error in a controller goes through
        // kernel.exception and renders as a 500, as Symfony's default (false)
        // would let it escape the kernel.
        $container->register(self::KERNEL_ID, HttpKernel::class)
            ->setArguments([
                new Reference('event_dispatcher'),
                new Reference(self::CONTROLLER_RESOLVER_ID),
                new Reference(self::REQUEST_STACK_ID),
                new Reference(ArgumentResolverDefinitions::ARGUMENT_RESOLVER),
                true,
            ])
            ->addTag('container.hot_path')
            ->addTag(HostVisibilityPass::HOST_ENTRY_TAG);
        $container->setAlias(HttpKernelInterface::class, self::KERNEL_ID)->setPublic(true);
    }

    /**
     * Symfony's own listeners, wired as FrameworkBundle wires them.
     */
    private static function registerSymfonyListeners(ContainerBuilder $container): void
    {
        $container->register(self::URL_MATCHER_ID, RedirectingUrlMatcher::class)
            ->setArguments([new Reference(RouteCollection::class), new Reference(RequestContext::class)]);

        $container->register('router_listener', RouterListener::class)
            ->setArguments([
                new Reference(self::URL_MATCHER_ID),
                new Reference(self::REQUEST_STACK_ID),
                new Reference(RequestContext::class),
                null,
                null,
                '%kernel.debug%',
            ])
            ->addTag('kernel.event_subscriber');

        // controller: null, so it maps the status and logs but renders nothing;
        // the framework renders in ExceptionRenderListener.
        $container->register('exception_listener', ErrorListener::class)
            ->setArguments([
                null,
                new Reference(self::ERROR_LOGGER_ID),
                '%kernel.debug%',
                self::exceptionsMapping($container),
                [],
            ])
            ->addTag('kernel.event_subscriber');

        $container->register('response_listener', ResponseListener::class)
            ->setArguments(['UTF-8'])
            ->addTag('kernel.event_subscriber');

        $container->register('middag.request_context_holder', RequestContextHolder::class)
            ->setArguments([new Reference(RequestContext::class)]);

        $container->register('locale_listener', LocaleListener::class)
            ->setArguments([
                new Reference(self::REQUEST_STACK_ID),
                $container->hasParameter('kernel.default_locale') ? '%kernel.default_locale%' : 'en',
                new Reference('middag.request_context_holder'),
            ])
            ->addTag('kernel.event_subscriber');

        $container->register('controller.cache_attribute_listener', CacheAttributeListener::class)
            ->setArguments([class_exists(ExpressionLanguage::class) ? new Definition(ExpressionLanguage::class) : null])
            ->addTag('kernel.event_subscriber');

        // The class exists on Symfony 8.x only. The factory tests it with
        // autoload on, before the compile: CacheAttributeListener tests the same
        // class with autoload off, and without this call it would subscribe to
        // the 7.4 events on an 8.x install.
        if (class_exists(ControllerAttributesListener::class)) {
            $container->register('kernel.controller_attributes_listener', ControllerAttributesListener::class)
                ->setArguments([[], class_exists(ExpressionLanguage::class) ? new Definition(ExpressionLanguage::class) : null])
                ->addTag('kernel.event_subscriber');
        }
    }

    /**
     * The framework's listeners, with the priorities of the event map.
     */
    private static function registerFrameworkListeners(ContainerBuilder $container): void
    {
        $reader = new Reference(self::ATTRIBUTE_READER_ID);
        $debug = '%kernel.debug%';

        self::listener($container, 'middag.listener.debug_mark', DebugMarkListener::class, [$debug]);
        self::listener($container, 'middag.listener.cors', CorsListener::class, [
            new Reference(RouteCollection::class),
            new Reference(RequestContext::class),
            new Reference(ControllerLocatorPass::LOCATOR_ID),
            '%' . ControllerLocatorPass::CLASSES_PARAMETER . '%',
        ]);
        if (!$container->hasParameter('middag.auth_challenge')) {
            $container->setParameter('middag.auth_challenge', 'Session');
        }

        self::registerAccess($container);

        self::listener($container, 'middag.listener.route_access', RouteAccessListener::class, [
            new Reference(self::ACCESS_GATE_ID),
            new Reference(self::ACCESS_READER_ID),
            new Reference(AuthenticatorInterface::class, ContainerBuilder::NULL_ON_INVALID_REFERENCE),
            '%middag.auth_challenge%',
            new Reference(self::ERROR_LOGGER_ID),
        ]);
        self::listener($container, 'middag.listener.route_middleware', RouteMiddlewareListener::class, [
            new Reference(RouteMiddlewareLocatorPass::LOCATOR_ID),
            $reader,
        ]);
        self::listener($container, 'middag.listener.controller_lifecycle', ControllerLifecycleListener::class);
        self::listener($container, 'middag.listener.controller_result', ControllerResultListener::class);
        self::listener($container, 'middag.listener.inertia_response', InertiaResponseListener::class);
        self::listener($container, 'middag.listener.wrapped_exception_unwrap', WrappedExceptionUnwrapListener::class);
        self::listener($container, 'middag.listener.exception_render', ExceptionRenderListener::class, [
            new Reference(ExceptionRendererInterface::class),
            $debug,
            new Reference(ValidationErrorSerializer::class),
            new Reference(FlashBag::class, ContainerBuilder::NULL_ON_INVALID_REFERENCE),
        ]);

        // The serializer uses the container's translator when one is bound.
        $container->register(ValidationErrorSerializer::class, ValidationErrorSerializer::class)
            ->setFactory([self::class, 'validationErrorSerializer'])
            ->setArguments([new Reference(TranslatorInterface::class, ContainerBuilder::NULL_ON_INVALID_REFERENCE)]);

        // A subscriber: it declares its own event and priority.
        $container->register('middag.listener.validation_failed', ValidationFailedListener::class)
            ->setArguments([new Definition(ValidationErrorBag::class), new Reference(RequestSerializerDefinitions::VALIDATOR_ID, ContainerBuilder::NULL_ON_INVALID_REFERENCE)])
            ->addTag('kernel.event_subscriber');
    }

    /**
     * The access gate and the reader of `#[Auth]`. The ports reach the gate by
     * constructor, as optional references: a reference keeps a private service
     * alive through the compile, so an authenticator that nothing else injects
     * is not dropped and the gate is never missing it by accident. The default
     * is derived from the authenticator (bound: login required, else public)
     * unless the composition sets `middag.access_default`; the value given here
     * is the one at registration time, and the access configuration pass
     * derives it again from the container it compiles, so an authenticator
     * bound after this call is still seen. The pass also fails the boot for a
     * pair that disagrees.
     */
    private static function registerAccess(ContainerBuilder $container): void
    {
        $optional = static fn (string $id): Reference => new Reference($id, ContainerBuilder::NULL_ON_INVALID_REFERENCE);

        $container->register(self::ACCESS_READER_ID, AccessRequirementReader::class);
        $container->register(self::ACCESS_GATE_ID, AccessGate::class)
            ->setArguments([
                '$authenticator' => $optional(AuthenticatorInterface::class),
                '$capabilities' => $optional(CapabilityCheckerInterface::class),
                '$default' => AccessDefault::forAuthenticator($container->has(AuthenticatorInterface::class)),
                '$logger' => new Reference(self::ERROR_LOGGER_ID),
            ])
            ->addTag(AccessConfigurationPass::DERIVED_DEFAULT_TAG);
    }

    /**
     * The `middag:routes:access` command, only when `symfony/console` is
     * installed. A host's console application finds it by the `console.command`
     * tag, and the host-entry tag keeps the service from being dropped.
     */
    private static function registerConsole(ContainerBuilder $container): void
    {
        if (!class_exists(Command::class)) {
            return;
        }

        $container->register(self::ROUTES_ACCESS_COMMAND_ID, RoutesAccessCommand::class)
            ->setArguments([
                new Reference(RouteCollection::class),
                new Reference(self::ACCESS_READER_ID),
                '$authenticatorBound' => $container->has(AuthenticatorInterface::class),
            ])
            ->addTag('console.command', ['command' => 'middag:routes:access'])
            ->addTag(HostVisibilityPass::HOST_ENTRY_TAG);
    }

    /**
     * `InertiaFactory` is the one Inertia entry an action may ask for by type.
     */
    private static function registerInertiaEntry(ContainerBuilder $container): void
    {
        if (!$container->has(InertiaFactory::class)) {
            $container->register(InertiaFactory::class, InertiaFactory::class)
                ->addTag(InertiaValueResolver::TAG);
        }
    }

    /**
     * Registers a listener with one `kernel.event_listener` tag per
     * `#[AsEventListener]` declaration of its class (class level, then each
     * method), so the attributes stay the source of event, method and priority.
     *
     * @param class-string $class
     * @param list<mixed>  $arguments
     */
    private static function listener(ContainerBuilder $container, string $id, string $class, array $arguments = []): void
    {
        $definition = $container->register($id, $class)->setArguments($arguments);
        $reflection = new ReflectionClass($class);

        foreach ($reflection->getAttributes(AsEventListener::class) as $attribute) {
            $declared = $attribute->newInstance();
            $definition->addTag('kernel.event_listener', self::tagAttributes($declared, '__invoke'));
        }

        foreach ($reflection->getMethods() as $method) {
            foreach ($method->getAttributes(AsEventListener::class) as $attribute) {
                $definition->addTag('kernel.event_listener', self::tagAttributes($attribute->newInstance(), $method->getName()));
            }
        }
    }

    /**
     * @return array<string, mixed>
     */
    private static function tagAttributes(AsEventListener $declared, string $defaultMethod): array
    {
        return array_filter([
            'event' => $declared->event,
            'method' => $declared->method ?? $defaultMethod,
            'priority' => $declared->priority,
        ], static fn (mixed $value): bool => null !== $value);
    }

    /**
     * The `exceptionsMapping` of the error listener: the entries the host set
     * in `middag.exceptions_mapping` before the call first (the first match by
     * `instanceof` wins), then the framework defaults, which fix a log level and
     * no status.
     *
     * @return array<class-string, array{log_level: null|string, status_code: null|int, log_channel: null|string}>
     */
    private static function exceptionsMapping(ContainerBuilder $container): array
    {
        $host = $container->hasParameter('middag.exceptions_mapping') ? $container->getParameter('middag.exceptions_mapping') : [];
        $mapping = [];

        foreach (is_array($host) ? $host : [] as $class => $entry) {
            $entry = is_array($entry) ? $entry : [];
            $mapping[$class] = [
                'log_level' => $entry['log_level'] ?? null,
                'status_code' => $entry['status_code'] ?? null,
                'log_channel' => $entry['log_channel'] ?? null,
            ];
        }

        foreach (self::DEFAULT_LOG_LEVELS as $class => $level) {
            $mapping[$class] ??= ['log_level' => $level, 'status_code' => null, 'log_channel' => null];
        }

        return $mapping;
    }
}
