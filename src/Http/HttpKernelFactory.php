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

use InvalidArgumentException;
use Middag\Framework\Bus\Contract\UserContextResolverInterface;
use Middag\Framework\Bus\DependencyInjection\MessengerDefinitions;
use Middag\Framework\Bus\DependencyInjection\UserContextMiddlewarePass;
use Middag\Framework\Bus\Worker\FailedWork;
use Middag\Framework\Http\ArgumentResolver\ArgumentResolverDefinitions;
use Middag\Framework\Http\ArgumentResolver\InertiaValueResolver;
use Middag\Framework\Http\Auth\ActingUser;
use Middag\Framework\Http\Console\RoutesAccessCommand;
use Middag\Framework\Http\Contract\AuthenticatorInterface;
use Middag\Framework\Http\Contract\CapabilityCheckerInterface;
use Middag\Framework\Http\Contract\ExceptionRendererInterface;
use Middag\Framework\Http\Contract\ResponseEmitterInterface;
use Middag\Framework\Http\Contract\RouteMiddlewareInterface;
use Middag\Framework\Http\Controller\LocatorControllerResolver;
use Middag\Framework\Http\DependencyInjection\AccessConfigurationPass;
use Middag\Framework\Http\DependencyInjection\CsrfServices;
use Middag\Framework\Http\EventListener\ControllerLifecycleListener;
use Middag\Framework\Http\EventListener\ControllerResultListener;
use Middag\Framework\Http\EventListener\CorsListener;
use Middag\Framework\Http\EventListener\DebugMarkListener;
use Middag\Framework\Http\EventListener\ExceptionRenderListener;
use Middag\Framework\Http\EventListener\InertiaResponseListener;
use Middag\Framework\Http\EventListener\RefusedFormListener;
use Middag\Framework\Http\EventListener\RequestIdListener;
use Middag\Framework\Http\EventListener\RouteAccessListener;
use Middag\Framework\Http\EventListener\RouteMiddlewareListener;
use Middag\Framework\Http\EventListener\UnmatchedAddressListener;
use Middag\Framework\Http\EventListener\ValidationFailedListener;
use Middag\Framework\Http\EventListener\WrappedExceptionUnwrapListener;
use Middag\Framework\Http\Inertia\InertiaConfiguration;
use Middag\Framework\Http\Inertia\InertiaFactory;
use Middag\Framework\Http\Inertia\InertiaRequestListener;
use Middag\Framework\Http\Inertia\InertiaSharedPropsResetter;
use Middag\Framework\Http\Inertia\SharedPropsProviderInterface;
use Middag\Framework\Http\Routing\ActionAttributeReader;
use Middag\Framework\Http\Routing\RedirectingUrlMatcher;
use Middag\Framework\Http\Routing\RequestContextHolder;
use Middag\Framework\Http\Security\AccessDefault;
use Middag\Framework\Http\Security\AccessGate;
use Middag\Framework\Http\Security\AccessRequirementReader;
use Middag\Framework\Http\Security\Contract\HostLoginPolicyInterface;
use Middag\Framework\Http\Security\CsrfTokenVerifierInterface;
use Middag\Framework\Http\Serializer\RequestSerializerDefinitions;
use Middag\Framework\Http\Session\FlashedErrors;
use Middag\Framework\Http\Session\FlashShareListener;
use Middag\Framework\Http\Session\HostSessionStorage;
use Middag\Framework\Http\Session\MockSessionCookieListener;
use Middag\Framework\Http\Session\RequestSessionListener;
use Middag\Framework\Http\Session\SaveSessionListener;
use Middag\Framework\Http\Session\SessionCacheControlListener;
use Middag\Framework\Http\Session\SessionStorageFactory;
use Middag\Framework\Http\Session\SessionTarget;
use Middag\Framework\Http\Validation\ValidationErrorBag;
use Middag\Framework\Kernel\ComponentIdentity;
use Middag\Framework\Kernel\Container\ControllerLocatorPass;
use Middag\Framework\Kernel\Container\HostVisibilityPass;
use Middag\Framework\Kernel\Container\KernelPasses;
use Middag\Framework\Kernel\Container\RouteMiddlewareLocatorPass;
use Middag\Framework\Kernel\Contract\HostComponentContextInterface;
use Middag\Framework\Kernel\EventListener\HttpResetServicesListener;
use Middag\Framework\Logging\Contract\SecretRedactorInterface;
use Middag\Framework\Logging\ErrorLogFallbackLogger;
use Middag\Framework\Logging\FailSafeLogger;
use Middag\Framework\Logging\LogTrace;
use Middag\Framework\Logging\RedactingLogger;
use Middag\Framework\Logging\Redactor\DefaultSecretRedactor;
use Middag\Framework\Logging\Redactor\ThrowableTextRedactor;
use Middag\Framework\Observability\Contract\ErrorReporterInterface;
use Middag\Framework\Observability\ErrorReports;
use Middag\Framework\Observability\RequestId;
use Middag\Framework\Translation\Resolver\ViolationKeyMap;
use Middag\Framework\Translation\TranslationProbeInterface;
use Psr\Log\LoggerInterface;
use ReflectionClass;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\DependencyInjection\Argument\ServiceClosureArgument;
use Symfony\Component\DependencyInjection\Argument\TaggedIteratorArgument;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\ExpressionLanguage\ExpressionLanguage;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Session\Attribute\AttributeBag;
use Symfony\Component\HttpFoundation\Session\Flash\AutoExpireFlashBag;
use Symfony\Component\HttpFoundation\Session\Flash\FlashBag;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\SessionInterface;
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
use Symfony\Contracts\Translation\TranslatorInterface;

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

    /** The service id of the Inertia request listener (the single Inertia writer). */
    public const string INERTIA_REQUEST_LISTENER_ID = 'middag.listener.inertia_request';

    /** The service id of the Inertia shared props resetter (`kernel.reset`). */
    public const string INERTIA_RESETTER_ID = 'middag.inertia.shared_props_resetter';

    /** The id of the controller resolver service. */
    public const string CONTROLLER_RESOLVER_ID = 'controller_resolver';

    /** The id of the URL matcher the router listener reads. */
    public const string URL_MATCHER_ID = 'middag.url_matcher';

    /** The parameter with the IP addresses and CIDR ranges of the systems whose own request id is kept beside ours. */
    public const string TRUSTED_CALLERS_PARAMETER = 'middag.request_id.trusted_callers';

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

    /** The id of the one `Session` service, which `registerSession()` registers. */
    public const string SESSION_ID = 'middag.session';

    /** The id of the storage factory the `Session` service is built by. */
    public const string SESSION_STORAGE_FACTORY_ID = 'middag.session.storage_factory';

    /** The id of the flash bag of the `Session` service. */
    public const string SESSION_FLASH_BAG_ID = 'middag.session.flash_bag';

    /** The id of the attribute bag of the `Session` service. */
    public const string SESSION_ATTRIBUTE_BAG_ID = 'middag.session.attribute_bag';

    /** The parameter that holds the session key of the attribute bag. */
    public const string ATTRIBUTES_KEY_PARAMETER = 'middag.session.attributes_key';

    /** The parameter that holds the session key of the flash bag. */
    public const string FLASH_KEY_PARAMETER = 'middag.session.flash_key';

    /** The parameter that holds the session key of the Inertia validation errors. */
    public const string ERRORS_KEY_PARAMETER = 'middag.session.errors_key';

    /** The parameter that holds the namespace of the CSRF tokens in the session. */
    public const string CSRF_NAMESPACE_PARAMETER = 'middag.session.csrf_namespace';

    /** The parameter that says a session is bound; the access gate reads it. */
    public const string SESSION_BOUND_PARAMETER = 'middag.session.bound';

    /** The standalone session key of the flash bag: Symfony's own. */
    private const string DEFAULT_FLASH_KEY = '_symfony_flashes';

    /** The standalone session key of the attribute bag: Symfony's own. */
    private const string DEFAULT_ATTRIBUTES_KEY = '_sf2_attributes';

    /** The standalone namespace of the CSRF tokens. */
    private const string DEFAULT_CSRF_NAMESPACE = '_csrf';

    /** The options `registerSession()` accepts. */
    private const array SESSION_OPTIONS = [
        'attributes_key', 'flash_key', 'errors_key', 'csrf_namespace', 'flash_bag', 'environment',
        'mock_storage', 'allow_same_site_none', 'lifetime', 'host_storage',
    ];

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

        // The standalone values; registerSession() overrides them by option.
        foreach ([
            self::FLASH_KEY_PARAMETER => self::DEFAULT_FLASH_KEY,
            self::ERRORS_KEY_PARAMETER => FlashedErrors::DEFAULT_KEY,
            self::CSRF_NAMESPACE_PARAMETER => self::DEFAULT_CSRF_NAMESPACE,
        ] as $name => $default) {
            if (!$container->hasParameter($name)) {
                $container->setParameter($name, $default);
            }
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

        // An Inertia shared props provider reaches the request listener through
        // the tagged iterator of this tag, ordered by its priority attribute.
        $container->registerForAutoconfiguration(SharedPropsProviderInterface::class)
            ->addTag(SharedPropsProviderInterface::TAG);

        // A route middleware is found through the locator of this tag.
        $container->registerForAutoconfiguration(RouteMiddlewareInterface::class)
            ->addTag(RouteMiddlewareLocatorPass::TAG);
    }

    /**
     * Registers the session of the composition: ONE Symfony `Session` service
     * (`new Session($storage, null, $flashBag, null)`, a `HostSession` over a
     * host storage), built when it is first requested through
     * {@see SessionStorageFactory}, and the listeners around it:
     *
     * - {@see RequestSessionListener} (`kernel.request`, 128);
     * - {@see FlashShareListener} (`kernel.request`, 120);
     * - {@see SaveSessionListener} (`kernel.response`, -1001), on the standalone
     *   target only: a host owns the write and the close;
     * - {@see SessionCacheControlListener} (`kernel.response`, -1000), on every
     *   target.
     *
     * It also binds the access gate to the session (`$sessionBound`) and to the
     * CSRF verifier port when the composition provides one, and registers the
     * CSRF services when the framework ships them.
     *
     * The session bag keys are options, so a host, where the plugins share the
     * user's session, passes the keys of its plugin (FW-021) without changing a
     * class. The standalone keeps Symfony's keys. They are exposed as
     * parameters: `middag.session.attributes_key` (`_sf2_attributes`),
     * `middag.session.flash_key` (`_symfony_flashes`),
     * `middag.session.errors_key` (`_middag_errors`) and
     * `middag.session.csrf_namespace` (`_csrf`).
     *
     * Options:
     *
     * - `attributes_key`, `flash_key`, `errors_key`, `csrf_namespace`: the keys above;
     * - `flash_bag`: `FlashBag::class` (default; a message lives until it is read)
     *   or `AutoExpireFlashBag::class` (a message lives exactly one request);
     * - `environment`: the composition's environment; `test` selects the mock
     *   storage (default: the `kernel.environment` parameter, when set);
     * - `mock_storage`: `true` selects the mock storage on any environment;
     * - `allow_same_site_none`: `true` lets a `SameSite=None` ini stand, with `Secure`;
     * - `lifetime`: the seconds a session lasts, so its record is kept until then
     *   (standalone only; default: the ini of PHP decides);
     * - `host_storage`: the service id of the {@see HostSessionStorage}
     *   (default: its class name), for {@see SessionTarget::Host}.
     *
     * Idempotent: a builder that already has the session service is left as it is.
     *
     * @param array<string, mixed> $options
     *
     * @throws InvalidArgumentException for an unknown option or a value of the wrong type
     */
    public static function registerSession(ContainerBuilder $container, SessionTarget $target, array $options = []): void
    {
        if ($container->hasDefinition(self::SESSION_ID)) {
            return;
        }

        $unknown = array_diff(array_keys($options), self::SESSION_OPTIONS);

        if ([] !== $unknown) {
            throw new InvalidArgumentException(sprintf('Unknown session option "%s"; expected one of: %s.', (string) reset($unknown), implode(', ', self::SESSION_OPTIONS)));
        }

        $flashBagClass = $options['flash_bag'] ?? FlashBag::class;

        if (!\is_string($flashBagClass) || !\in_array($flashBagClass, [FlashBag::class, AutoExpireFlashBag::class], true)) {
            throw new InvalidArgumentException('The "flash_bag" option is FlashBag::class or AutoExpireFlashBag::class.');
        }

        $keys = [
            self::ATTRIBUTES_KEY_PARAMETER => $options['attributes_key'] ?? self::DEFAULT_ATTRIBUTES_KEY,
            self::FLASH_KEY_PARAMETER => $options['flash_key'] ?? self::DEFAULT_FLASH_KEY,
            self::ERRORS_KEY_PARAMETER => $options['errors_key'] ?? FlashedErrors::DEFAULT_KEY,
            self::CSRF_NAMESPACE_PARAMETER => $options['csrf_namespace'] ?? self::DEFAULT_CSRF_NAMESPACE,
        ];

        foreach ($keys as $name => $value) {
            if (!\is_string($value) || '' === $value) {
                throw new InvalidArgumentException(sprintf('The session key of "%s" must be a non-empty string.', $name));
            }

            $container->setParameter($name, $value);
        }

        $lifetime = $options['lifetime'] ?? null;

        if (null !== $lifetime && (!\is_int($lifetime) || $lifetime < 1)) {
            throw new InvalidArgumentException('The "lifetime" option is a positive number of seconds.');
        }

        // The log asks who acts in another way where the host owns the session.
        $container->setParameter(ActingUser::HOST_SESSION_PARAMETER, SessionTarget::Host === $target);

        $environment = $options['environment'] ?? ($container->hasParameter('kernel.environment') ? $container->getParameter('kernel.environment') : null);
        $hostStorageId = $options['host_storage'] ?? HostSessionStorage::class;

        $container->register(self::SESSION_STORAGE_FACTORY_ID, SessionStorageFactory::class)
            ->setArguments([
                '$target' => $target,
                '$environment' => \is_string($environment) ? $environment : null,
                '$mockStorage' => true === ($options['mock_storage'] ?? false),
                '$allowSameSiteNone' => true === ($options['allow_same_site_none'] ?? false),
                '$hostStorage' => new Reference(\is_string($hostStorageId) ? $hostStorageId : HostSessionStorage::class, ContainerBuilder::NULL_ON_INVALID_REFERENCE),
                '$sessionLifetime' => $lifetime,
            ]);

        $container->register(self::SESSION_FLASH_BAG_ID, $flashBagClass)
            ->setArguments(['%' . self::FLASH_KEY_PARAMETER . '%']);
        $container->register(self::SESSION_ATTRIBUTE_BAG_ID, AttributeBag::class)
            ->setArguments(['%' . self::ATTRIBUTES_KEY_PARAMETER . '%']);

        // One instance for the session listener, the save step, the CSRF token
        // storage and the authenticator. The factory builds it on first use.
        $container->register(self::SESSION_ID, Session::class)
            ->setFactory([new Reference(self::SESSION_STORAGE_FACTORY_ID), 'createSession'])
            ->setArguments([new Reference(self::REQUEST_STACK_ID), new Reference(self::SESSION_FLASH_BAG_ID), new Reference(self::SESSION_ATTRIBUTE_BAG_ID)])
            ->addTag(HostVisibilityPass::HOST_ENTRY_TAG);
        $container->setAlias(SessionInterface::class, self::SESSION_ID);

        // The host's storage, when one is bound, tells the session listeners
        // and the CSRF verifier whether the host has a session open.
        $hostStorage = \is_string($hostStorageId) ? $hostStorageId : HostSessionStorage::class;
        $container->setParameter(AccessConfigurationPass::HOST_STORAGE_PARAMETER, $hostStorage);

        self::listener($container, 'middag.listener.request_session', RequestSessionListener::class, [
            new Reference(self::SESSION_ID),
            new Reference($hostStorage, ContainerBuilder::NULL_ON_INVALID_REFERENCE),
        ]);
        self::listener($container, 'middag.listener.flash_share', FlashShareListener::class, [
            '%' . self::ERRORS_KEY_PARAMETER . '%',
            new Reference($hostStorage, ContainerBuilder::NULL_ON_INVALID_REFERENCE),
        ]);
        self::listener($container, 'middag.listener.session_cache_control', SessionCacheControlListener::class);

        if (SessionTarget::Standalone === $target) {
            self::listener($container, 'middag.listener.save_session', SaveSessionListener::class, [new Reference(self::SESSION_ID)]);
        }

        // The mock storage sends no cookie: carry its id as Symfony's session
        // listener does, so a test client sees the previous session.
        if (true === ($options['mock_storage'] ?? false) || 'test' === $environment) {
            self::listener($container, 'middag.listener.mock_session_cookie', MockSessionCookieListener::class, [new Reference(self::SESSION_ID)]);
        }

        // The gate: a session is bound, and the verifier port decides the token.
        $container->setParameter(self::SESSION_BOUND_PARAMETER, true);

        if ($container->hasDefinition(self::ACCESS_GATE_ID)) {
            $container->getDefinition(self::ACCESS_GATE_ID)
                ->setArgument('$sessionBound', true)
                ->setArgument('$csrf', new Reference(CsrfTokenVerifierInterface::class, ContainerBuilder::NULL_ON_INVALID_REFERENCE));
        }

        // The CSRF services belong to the session composition; the class is
        // guarded so the registration also works where the CSRF branch is absent.
        if (class_exists(CsrfServices::class)) {
            CsrfServices::register($container);
        }
    }

    /**
     * @internal service factory of the validation error serializer
     */
    public static function validationErrorSerializer(?TranslatorInterface $translator, ?TranslationProbeInterface $probe = null): ValidationErrorSerializer
    {
        if (!$translator instanceof TranslatorInterface) {
            return ValidationErrorSerializer::standalone();
        }

        return new ValidationErrorSerializer($translator, $probe);
    }

    /**
     * The one {@see ViolationKeyMap} of the container: private, registered only
     * when the host has not bound the id (a definition or an alias) already. A
     * host that binds its own after this call replaces it the same way.
     *
     * @internal shared by the HTTP and form defaults
     */
    public static function registerViolationKeyMap(ContainerBuilder $container): void
    {
        if (!$container->has(ViolationKeyMap::class)) {
            $container->register(ViolationKeyMap::class, ViolationKeyMap::class);
        }
    }

    /**
     * Who acts, for the log. {@see self::registerSession()} says whether the host
     * owns the session; where it is never called, the answer is the careful one,
     * which opens no session.
     *
     * @internal shared by the logging defaults
     */
    public static function registerActingUser(ContainerBuilder $container): void
    {
        if (!$container->hasParameter(ActingUser::HOST_SESSION_PARAMETER)) {
            $container->setParameter(ActingUser::HOST_SESSION_PARAMETER, false);
        }

        $optional = static fn (string $id): Reference => new Reference($id, ContainerBuilder::NULL_ON_INVALID_REFERENCE);

        self::listener($container, ActingUser::class, ActingUser::class, [
            new ServiceClosureArgument(new Reference(UserContextResolverInterface::class)),
            '%' . ActingUser::HOST_SESSION_PARAMETER . '%',
            $optional(self::REQUEST_STACK_ID),
            $optional(UserContextMiddlewarePass::FRAME_ID),
            new ServiceClosureArgument($optional(AuthenticatorInterface::class)),
            $optional(self::ACCESS_READER_ID),
            $optional(FailedWork::class),
        ]);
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
                ->setArguments(['%kernel.debug%', new Reference(ValidationErrorSerializer::class, ContainerBuilder::NULL_ON_INVALID_REFERENCE), new Reference(ViolationKeyMap::class)]);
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
        // No configurator binds the stack to the Inertia entry points: the
        // Inertia request listener binds it on the main request it serves.
        $container->register(self::REQUEST_STACK_ID, RequestStack::class)
            ->addTag(HostVisibilityPass::HOST_ENTRY_TAG);
        $container->setAlias(RequestStack::class, self::REQUEST_STACK_ID);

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
        $container->setAlias(HttpKernelInterface::class, self::KERNEL_ID);
    }

    /**
     * With no logger bound the reports go on, and nobody reads the notices about them.
     */
    private static function registerErrorReports(ContainerBuilder $container): void
    {
        if (!$container->has(ErrorReporterInterface::class) || !$container->has(LogTrace::class)) {
            return;
        }

        $container->register(ErrorReports::class, ErrorReports::class)
            ->setArguments([
                new ServiceClosureArgument(new Reference(ErrorReporterInterface::class)),
                new Reference(LogTrace::class),
                new Definition(ThrowableTextRedactor::class, [
                    $container->has(SecretRedactorInterface::class) ? new Reference(SecretRedactorInterface::class) : new Definition(DefaultSecretRedactor::class),
                ]),
                new Reference(self::ERROR_LOGGER_ID),
            ])
            ->addTag('kernel.event_subscriber')
            ->addTag(HostVisibilityPass::HOST_ENTRY_TAG);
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
        self::registerErrorReports($container);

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

        if (!$container->has(RequestId::class)) {
            $container->register(RequestId::class, RequestId::class);
        }

        if (!$container->hasParameter(self::TRUSTED_CALLERS_PARAMETER)) {
            $container->setParameter(self::TRUSTED_CALLERS_PARAMETER, []);
        }

        self::listener($container, 'middag.listener.request_id', RequestIdListener::class, [
            new Reference(RequestId::class),
            '%' . self::TRUSTED_CALLERS_PARAMETER . '%',
        ]);
        self::listener($container, 'middag.listener.debug_mark', DebugMarkListener::class, [$debug]);
        self::listener($container, 'middag.listener.cors', CorsListener::class, [
            new Reference(RouteCollection::class),
            new Reference(RequestContext::class),
            new Reference(ControllerLocatorPass::LOCATOR_ID),
            '%' . ControllerLocatorPass::CLASSES_PARAMETER . '%',
            new Reference(CorsListener::GLOBAL_POLICY_ID, ContainerBuilder::NULL_ON_INVALID_REFERENCE),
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
            new Reference(HostLoginPolicyInterface::class, ContainerBuilder::NULL_ON_INVALID_REFERENCE),
        ]);
        self::listener($container, 'middag.listener.route_middleware', RouteMiddlewareListener::class, [
            new Reference(RouteMiddlewareLocatorPass::LOCATOR_ID),
            $reader,
        ]);
        self::listener($container, 'middag.listener.controller_lifecycle', ControllerLifecycleListener::class);
        self::listener($container, 'middag.listener.controller_result', ControllerResultListener::class);
        self::listener($container, 'middag.listener.inertia_response', InertiaResponseListener::class, [
            '%' . self::ERRORS_KEY_PARAMETER . '%',
        ]);
        self::listener($container, self::INERTIA_REQUEST_LISTENER_ID, InertiaRequestListener::class, [
            new Reference(self::REQUEST_STACK_ID),
            new Reference(InertiaConfiguration::class, ContainerBuilder::NULL_ON_INVALID_REFERENCE),
            new ServiceClosureArgument(new Reference(self::INERTIA_RESETTER_ID)),
            new TaggedIteratorArgument(SharedPropsProviderInterface::TAG, needsIndexes: true),
        ]);
        $container->register(self::INERTIA_RESETTER_ID, InertiaSharedPropsResetter::class)
            ->setArguments([new Reference(self::INERTIA_REQUEST_LISTENER_ID)])
            ->addTag('kernel.reset', ['method' => 'reset']);
        self::listener($container, 'middag.listener.http_reset_services', HttpResetServicesListener::class, [
            new Reference(MessengerDefinitions::SERVICES_RESETTER, ContainerBuilder::NULL_ON_INVALID_REFERENCE),
        ]);
        self::listener($container, 'middag.listener.refused_form', RefusedFormListener::class);
        self::listener($container, 'middag.listener.unmatched_address', UnmatchedAddressListener::class);
        self::listener($container, 'middag.listener.wrapped_exception_unwrap', WrappedExceptionUnwrapListener::class);
        self::listener($container, 'middag.listener.exception_render', ExceptionRenderListener::class, [
            new Reference(ExceptionRendererInterface::class),
            $debug,
            new Reference(ValidationErrorSerializer::class),
            '%' . self::ERRORS_KEY_PARAMETER . '%',
        ]);

        // The serializer uses the container's translator when one is bound.
        $container->register(ValidationErrorSerializer::class, ValidationErrorSerializer::class)
            ->setFactory([self::class, 'validationErrorSerializer'])
            ->setArguments([
                new Reference(TranslatorInterface::class, ContainerBuilder::NULL_ON_INVALID_REFERENCE),
                new Reference(TranslationProbeInterface::class, ContainerBuilder::NULL_ON_INVALID_REFERENCE),
            ]);

        // The bag renders a masked message through the bound translator, as the
        // form engine does, so the 422 and the flash keep the locale.
        // The key map is a private service a host swaps by id or alias.
        self::registerViolationKeyMap($container);
        $container->register(ValidationErrorBag::class, ValidationErrorBag::class)
            ->setArgument('$keyMap', new Reference(ViolationKeyMap::class))
            ->setArgument('$translator', new Reference(TranslatorInterface::class, ContainerBuilder::NULL_ON_INVALID_REFERENCE));

        // A subscriber: it declares its own event and priority.
        $container->register('middag.listener.validation_failed', ValidationFailedListener::class)
            ->setArguments([new Reference(ValidationErrorBag::class), new Reference(RequestSerializerDefinitions::MAPPED_INPUT_VALIDATOR_ID, ContainerBuilder::NULL_ON_INVALID_REFERENCE)])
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

        // The default CSRF token id is the component's (FW-015, Component state).
        $container->register(self::ACCESS_READER_ID, AccessRequirementReader::class)
            ->setArguments([
                // Registered by the adapter's configure(), before this point; the standalone binds none.
                '$component' => $container->has(HostComponentContextInterface::class) ? $optional(HostComponentContextInterface::class) : null,
                '$applicationId' => $container->hasParameter(ComponentIdentity::PARAMETER) ? '%' . ComponentIdentity::PARAMETER . '%' : null,
                // A composition with no identity says so once, through PHP's error log.
                '$logger' => $container->has(HostComponentContextInterface::class) || $container->hasParameter(ComponentIdentity::PARAMETER) ? null : new Definition(ErrorLogFallbackLogger::class),
            ]);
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
