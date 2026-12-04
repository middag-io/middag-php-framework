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

use Closure;
use JsonSerializable;
use LogicException;
use Middag\Framework\Exception\MiddagAuthenticationException;
use Middag\Framework\Exception\MiddagValidationException;
use Middag\Framework\Http\Attribute\Auth;
use Middag\Framework\Http\Attribute\Cors;
use Middag\Framework\Http\Attribute\Middleware;
use Middag\Framework\Http\Auth\CapabilityRequirement;
use Middag\Framework\Http\Auth\DeclarationScope;
use Middag\Framework\Http\Contract\AuthenticatorInterface;
use Middag\Framework\Http\Contract\CapabilityDefinitionInterface;
use Middag\Framework\Http\Contract\CapabilityRequirementAwareInterface;
use Middag\Framework\Http\Contract\ControllerInterface;
use Middag\Framework\Http\Contract\ExceptionRendererInterface;
use Middag\Framework\Http\Contract\HttpKernelInterface;
use Middag\Framework\Http\Contract\MethodArgumentResolverInterface;
use Middag\Framework\Http\Contract\PublicRouteAwareInterface;
use Middag\Framework\Http\Contract\RouteMiddlewareInterface;
use Middag\Framework\Http\Inertia\InertiaAdapter;
use Middag\Framework\Http\Middleware\ShareFlashMiddleware;
use Middag\Framework\Http\Resolver\BackedEnumResolver;
use Middag\Framework\Http\Resolver\ContainerResolver;
use Middag\Framework\Http\Resolver\DateTimeResolver;
use Middag\Framework\Http\Resolver\FormRequestResolver;
use Middag\Framework\Http\Resolver\FormResolver;
use Middag\Framework\Http\Resolver\InertiaResolver;
use Middag\Framework\Http\Resolver\MethodParameterResolver;
use Middag\Framework\Http\Resolver\RequestResolver;
use Middag\Framework\Http\Resolver\RouteParameterResolver;
use Middag\Framework\Http\Resolver\UidResolver;
use Middag\Framework\Http\Resolver\ValidatedDtoResolver;
use Middag\Framework\Http\Response\CacheHeaderApplier;
use Middag\Framework\Http\Response\CorsHeaderApplier;
use Middag\Framework\Http\Response\ErrorEnvelope;
use Middag\Framework\Http\Response\ThrowableResponseMapper;
use Middag\Framework\Http\Routing\RedirectingUrlMatcher;
use Middag\Framework\Http\Routing\RouteMiddlewareStack;
use Middag\Framework\Http\Session\FlashBag;
use Middag\Framework\Translation\Contract\TranslatorInterface;
use Middag\Framework\Translation\FallbackTranslator;
use Psr\Container\ContainerExceptionInterface;
use Psr\Container\ContainerInterface;
use Psr\Container\NotFoundExceptionInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Log\LoggerInterface;
use ReflectionAttribute;
use ReflectionClass;
use ReflectionFunction;
use ReflectionMethod;
use RuntimeException;
use Symfony\Bridge\PsrHttpMessage\Factory\HttpFoundationFactory;
use Symfony\Bridge\PsrHttpMessage\Factory\PsrHttpFactory;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\Cache;
use Symfony\Component\Routing\Exception\MethodNotAllowedException;
use Symfony\Component\Routing\Exception\ResourceNotFoundException;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\RouteCollection;
use Throwable;

/**
 * HTTP Kernel.
 *
 * PSR-15 RequestHandler. Receives a PSR-7 ServerRequest, internally bridges to
 * Symfony HttpFoundation for route matching, controller resolution and
 * parameter injection, and returns a PSR-7 Response.
 *
 * Symfony HttpFoundation is an implementation detail of the kernel; the public
 * boundary is PSR-15 to integrate with PSR-15 middleware ecosystems and any
 * host's PSR-15 native router (Slim/FastRoute-based).
 *
 * Controllers may keep their HttpFoundation signature (`Request -> Response`) —
 * the resolvers operate on the internal bridged request. Only the kernel
 * boundary speaks PSR-7.
 *
 * Extension base for host adapters. The Moodle and WordPress adapters subclass
 * this class, so it is deliberately non-final. The constructor signature and
 * the protected seams below are part of the `@api` contract; everything else
 * in the class is an implementation detail. The seams are:
 *
 * - {@see self::handleSymfony()}: wrap the HttpFoundation dispatch;
 * - {@see self::applyRouteAuth()}: apply the route's `#[Auth]` flags;
 * - {@see self::applyPlatformAuth()}: apply platform-specific auth attributes.
 *
 * @api
 *
 * @see HttpKernelInterface
 */
class HttpKernel implements HttpKernelInterface
{
    /**
     * The constructor is part of the `@api` contract: adapter subclasses call
     * it (directly or through `parent::__construct()`), so its parameters change
     * only as the versioning rules allow.
     */
    public function __construct(
        private readonly ContainerInterface $container,
        private readonly RouteCollection $routes,
        private readonly RequestContext $context,
        private readonly HttpFoundationFactory $foundationFactory,
        private readonly PsrHttpFactory $psrFactory,
        private readonly ?bool $debug = null,
        private readonly ?ExceptionRendererInterface $exceptionRenderer = null,
        private readonly ?string $basePath = null,
    ) {}

    /**
     * Handle the HTTP Request cycle.
     *
     * 1. Convert PSR-7 ServerRequest to HttpFoundation Request (internal bridge).
     * 2. Answer a CORS preflight (OPTIONS with `Origin` and
     *    `Access-Control-Request-Method`) for a route that carries `#[Cors]`,
     *    before authentication. Any other OPTIONS request is matched like any
     *    other method (usually a 405 with `Allow`, or a 404).
     * 3. Match the request to a Route, as Symfony's RouterListener does: the
     *    routing context is synced from the request, a route condition sees
     *    `request`, `context` and `params`, the request attributes get
     *    `_route`, `_controller`, `_route_params` and the route parameters, and a
     *    GET or HEAD request that differs only by its trailing slash or its
     *    scheme gets a 301 to the canonical URL.
     * 4. Resolve the Controller from the Container.
     * 5. Execute the Controller (HttpFoundation Request/Response inside). The
     *    arguments of a controller action or a route closure are resolved by
     *    name, as Symfony's ArgumentResolver does: the Request, services and
     *    route parameters coerced to the declared scalar type, a backed enum,
     *    a date or a Symfony uid (a value that cannot be coerced is a 404), a
     *    variadic spread from an array route value, then the default value or
     *    `null` for a nullable argument. Symfony's `#[Map*]` value resolver
     *    attributes are refused with a LogicException. What the handler returns goes through
     *    the kernel's built-in `kernel.view`: a Response is the response, an
     *    array, a JsonSerializable or any other object becomes a JsonResponse,
     *    and null or a scalar is a LogicException (a 500), as in Symfony when
     *    no view listener answers.
     * 6. Finalize the response, success or error alike: `Vary: X-Inertia`, the
     *    action's `#[Cors]` and `#[Cache]` headers, then
     *    {@see Response::prepare()} (UTF-8 charset by default, no body for HEAD
     *    and 204/304, Secure cookies on HTTPS), as Symfony's response listeners do.
     * 7. Bridge the HttpFoundation Response back to PSR-7 and return.
     */
    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $symfonyRequest = $this->foundationFactory->createRequest($request);

        $symfonyResponse = $this->handleSymfony($symfonyRequest);

        // Last step before the bridge, so headers and cookies an adapter adds
        // around handleSymfony() are prepared too: host emitters only see the
        // PSR-7 response. Symfony's ResponseListener sets the charset first.
        if (null === $symfonyResponse->getCharset()) {
            $symfonyResponse->setCharset('UTF-8');
        }

        $symfonyResponse->prepare($symfonyRequest);

        return $this->psrFactory->createResponse($symfonyResponse);
    }

    /**
     * Core dispatch loop on HttpFoundation Request/Response.
     *
     * Kept separate from {@see self::handle()} so internal sub-requests and tests
     * can drive the kernel with HttpFoundation directly without paying the
     * PSR-7 bridge cost twice. Public callers must use {@see self::handle()}.
     *
     * The returned response is finalized, success or error alike: it varies on
     * `X-Inertia` and carries the action's `#[Cors]` and `#[Cache]` headers.
     * {@see self::handle()} then calls {@see Response::prepare()} on it before
     * the PSR-7 bridge.
     *
     * Seam for adapters: an override may call the parent and then decorate the
     * returned response (for example add a CSRF cookie or headers). It must
     * return the response of the parent call or an equivalent one, and must not
     * bypass dispatch.
     */
    protected function handleSymfony(Request $symfonyRequest): Response
    {
        $action = null;
        $response = $this->dispatch($symfonyRequest, $action);

        $this->finalizeResponse($symfonyRequest, $response, $action);

        return $response;
    }

    /**
     * Read the route's #[Auth] attribute (method, then class as fallback) and
     * apply the authentication/authorization flags on the controller before
     * preHandle().
     *
     * Precedence: attribute on the method > attribute on the class > none (no flags).
     *
     * After applying flags from the platform-agnostic `Auth` contract, always
     * delegates to {@see self::applyPlatformAuth()}, for a public route
     * (`#[Auth(login: false)]`) and a route without `#[Auth]` too — a no-op hook in the framework,
     * overridden by adapters (Moodle, WordPress) to read platform-specific
     * attributes (e.g. `#[Sesskey]` on Moodle, `#[Nonce]` on WordPress).
     *
     * Seam for adapters: an override may replace how the generic `#[Auth]` flags
     * reach the controller, but should keep the call to
     * {@see self::applyPlatformAuth()} so platform attributes still apply.
     */
    protected function applyRouteAuth(ControllerInterface $controller, string $method): void
    {
        $auth = $this->resolveAuth($controller, $method);

        if ($auth instanceof Auth && $auth->login) {
            $this->applyLoginRequirement($controller, $auth);
        } elseif ($auth instanceof Auth && $controller instanceof PublicRouteAwareInterface) {
            // Public route: signal controllers that run their own auth pass
            // (via the opt-in PublicRouteAwareInterface) to skip it. Page
            // controllers do not implement it and are left untouched
            // (handle() already honours the flags).
            $controller->disableAuthentication();
        }

        // Every route reaches the platform hook, a public one included, so
        // platform attributes that relax or add checks (a CSRF opt-out, say)
        // apply to it too.
        $this->applyPlatformAuth($controller, $method);
    }

    /**
     * Hook for adapters to apply platform-specific auth attributes
     * (e.g. `#[Sesskey]` on Moodle, `#[Nonce]` on WordPress).
     *
     * The default implementation is a no-op. Subclasses override to read their
     * own attributes via reflection and apply flags on the controller.
     *
     * Seam for adapters: an override may read platform attributes from the
     * controller class or method and set flags on the controller. It runs once
     * per dispatched route, public routes included, after the generic `#[Auth]`
     * flags and before the controller handles the request, and must not write
     * the response.
     */
    protected function applyPlatformAuth(ControllerInterface $controller, string $method): void
    {
        // No-op in the framework. Adapters override.
    }

    /**
     * Forward a login-required #[Auth] to the controller: the login flag, the
     * string capability surface and, for adapters that opt in, the rich
     * CapabilityRequirement list.
     */
    private function applyLoginRequirement(ControllerInterface $controller, Auth $auth): void
    {
        $controller->setRequireLogin();

        // String surface: the union of capabilities with the nearest declared
        // context and instance id. Exact only when every declaration on the
        // path shares one scope; the requirements below keep each capability's
        // own scope, and adapters should prefer them.
        if ($auth->capabilities !== []) {
            $controller->setRequireCapabilities($auth->capabilities, $auth->context, $auth->instanceId);
        }

        // Rich surface: forward the full CapabilityRequirement list to
        // adapters that opt in, so per-requirement context/host/definition
        // survives instead of being flattened to the class-wide context.
        // The string-surface call above stays for adapters that do not implement it.
        if ($auth->requirements !== [] && $controller instanceof CapabilityRequirementAwareInterface) {
            $controller->setRequireCapabilityRequirements($auth->requirements);
        }
    }

    /**
     * Match, resolve and execute the controller; map any failure to a response.
     *
     * $action receives the resolved [instance, method] action as soon as it is
     * known, so the finalization applies its response attributes to an error
     * response too; `cache` holds its `#[Cache]` attributes only once the
     * call reaches the action, after preHandle(), argument resolution and the
     * route middleware (Symfony sets `_cache` after the controller arguments),
     * so a refusal from any of them gets no cache header.
     *
     * @param null|array{controller: object|string, method: string, cache: list<Cache>} $action
     */
    private function dispatch(Request $symfonyRequest, ?array &$action): Response
    {
        $isJson = ThrowableResponseMapper::isJsonRequest($symfonyRequest);

        // StandaloneKernel::handle($request, $type, false) asks for the
        // throwable instead of an error response, as Symfony's HttpKernel
        // does with $catch false. The flag is transport, not a route value.
        $catch = !$symfonyRequest->attributes->getBoolean(ThrowableResponseMapper::NO_CATCH_ATTRIBUTE);
        $symfonyRequest->attributes->remove(ThrowableResponseMapper::NO_CATCH_ATTRIBUTE);

        try {
            // Sync the routing context with the real request BEFORE matching, as
            // Symfony's RouterListener does: method, host, scheme, ports, base
            // URL, path info and query string. Method-restricted routes match out
            // of the box, and absolute URLs (generated or redirects) keep the port.
            $this->context->fromRequest($symfonyRequest);

            // Honour the entry-point base path (white-label multi-plugin): an
            // explicit base path wins over the one derived from the request's
            // script path. A UrlGenerator sharing this context then prefixes
            // named URLs so each plugin's routes resolve under its own entry point.
            if (null !== $this->basePath) {
                $this->context->setBaseUrl($this->basePath);
            }

            // A CORS preflight is answered only for a route that carries #[Cors],
            // before authentication; any other OPTIONS request is matched below
            // like any other method.
            if (($preflight = $this->buildCorsPreflightResponse($symfonyRequest)) instanceof Response) {
                return $preflight;
            }

            // GET and HEAD requests that differ from a route only by the trailing
            // slash, or that hit a route requiring another scheme, are redirected
            // (301) to the canonical URL, as Symfony does.
            // The request itself is matched, so a route condition sees it as
            // `request`, as in Symfony's RouterListener.
            $matcher = new RedirectingUrlMatcher($this->routes, $this->context);
            $parameters = $matcher->matchRequest($symfonyRequest);

            if (is_string($redirectUrl = $parameters[RedirectingUrlMatcher::REDIRECT_URL] ?? null)) {
                return new RedirectResponse($redirectUrl, Response::HTTP_MOVED_PERMANENTLY);
            }

            // Extract special Symfony route parameters
            $controller = $parameters['_controller'];
            $routeName = is_string($parameters['_route'] ?? null) ? $parameters['_route'] : '';

            // Route middleware declared imperatively by the registrar (a host
            // adapter or a fluent facade downstream) travels on the route
            // defaults. Read it before the keys are stripped: they are kernel
            // vocabulary, not handler arguments, so they must not survive into
            // the handler arguments or the request attributes below.
            $middlewareStack = RouteMiddlewareStack::fromRouteDefaults($routeName, $parameters);

            unset(
                $parameters[RouteMiddlewareStack::MIDDLEWARE_DEFAULT],
                $parameters[RouteMiddlewareStack::WITHOUT_MIDDLEWARE_DEFAULT],
            );

            // Populate request attributes as Symfony's RouterListener does: every
            // matched parameter (`_route` and `_controller` included), plus
            // `_route_params` with the parameters other than those two. Enables
            // $request->attributes->get('_route') and ->get('param') in controllers.
            $symfonyRequest->attributes->add($parameters);
            unset($parameters['_controller'], $parameters['_route']);
            $symfonyRequest->attributes->set('_route_params', $parameters);

            // The controller's error helpers attach their debug detail only
            // when the host turned debug on for this kernel.
            ErrorEnvelope::markDebug($symfonyRequest, $this->debug === true);

            // Execute Controller
            $resolved = $this->resolveController($controller, $symfonyRequest);

            // An invokable controller object takes the controller path (auth gate,
            // lifecycle), not the closure path. An invokable handler that is not
            // a controller but declares #[Auth] is refused, never run unchecked.
            // Closures: a closure is never gated, so one that carries protection
            // is refused; a first-class callable of a controller action
            // ($controller->act(...), Closure::fromCallable(), __call included) is
            // routed as [controller, action]; a named closure of anything else
            // that sits under #[Auth] (static controller actions, __callStatic,
            // guarded non-controllers) is refused, never run unchecked.
            if ($resolved instanceof Closure) {
                $resolved = $this->routeClosure($resolved, $symfonyRequest);
            }

            if (is_object($resolved) && !$resolved instanceof Closure && method_exists($resolved, '__invoke')) {
                if ($resolved instanceof ControllerInterface) {
                    $resolved->setContainer($this->container);
                    $resolved->setRequest($symfonyRequest);
                    $resolved = [$resolved, '__invoke'];
                } else {
                    $this->refuseUncheckedHandler($resolved, '__invoke');
                }
            }

            // Handle closures/callables directly. A closure has no class/method to
            // reflect, so its chain is whatever the route declared — but it IS a
            // chain: skipping it here is what left `Route::…->middleware()` on a
            // closure handler silently unprotected. Its arguments are resolved
            // by name through the same resolver chain as a controller action,
            // as Symfony's ArgumentResolver does for any controller callable:
            // the route defaults that are not placeholders (`_format`,
            // `_locale`) never shift them.
            if (is_callable($resolved) && !is_array($resolved)) {
                $handler = Closure::fromCallable($resolved);
                // The arguments are resolved inside the chain, so a route
                // middleware refuses before any argument is coerced, built or
                // validated.
                $parameterResolver = $this->buildParameterResolver($symfonyRequest);
                $call = static fn (): mixed => $handler(...$parameterResolver->resolveClosureArguments($handler, $parameters));
                $middlewares = $this->resolveRouteMiddleware($middlewareStack);

                $response = $middlewares === []
                    ? $call()
                    : $this->runRouteMiddleware(
                        $middlewares,
                        $symfonyRequest,
                        static fn (): Response => self::controllerResponse($call()),
                    );
            } else {
                // Handle [instance, method] format
                [$controllerInstance, $method] = $resolved;
                $action = ['controller' => $controllerInstance, 'method' => $method, 'cache' => []];

                if (!$controllerInstance instanceof ControllerInterface) {
                    $this->refuseUncheckedHandler($controllerInstance, $method);
                }

                if ($controllerInstance instanceof ControllerInterface) {
                    // 1. Apply auth flags declared via #[Auth] on the route or class.
                    $this->applyRouteAuth($controllerInstance, $method);

                    // 2. OSS #[Auth] gate: denies unauthenticated access when an
                    //    AuthenticatorInterface is in the container (inert without it → adapters intact).
                    if (($denied = $this->guardAuthenticatedAccess($controllerInstance, $method, $symfonyRequest, $isJson)) instanceof Response) {
                        return $denied;
                    }
                }

                // #[Cache] is read before the action runs, so an argument the
                // kernel cannot honour fails before any side effect. It applies
                // only once the call reaches the action, as Symfony sets `_cache`
                // after the controller arguments: a refusal from preHandle(),
                // argument resolution or a route middleware gets no cache header.
                $cache = CacheHeaderApplier::attributes($controllerInstance, $method);

                if ($controllerInstance instanceof ControllerInterface) {
                    // 3. Lifecycle: preHandle() always before the action.
                    //    api controllers: dual auth + handle() run here.
                    //    page controllers: empty hook; handle() stays lazy via render().
                    $controllerInstance->preHandle();
                }

                // Build the resolver per-request so every resolver receives the same
                // $request instance — the one that already has route params in attributes.
                // A container-registered resolver would hold a different Request object
                // (created during boot) and would miss $request->attributes route params.
                $parameterResolver = $this->buildParameterResolver($symfonyRequest);
                $args = $parameterResolver->resolveArguments($controllerInstance, $method, $parameters);

                // Wrap the action in the declared chain: route defaults outermost,
                // then class-level #[Middleware], then method-level. Zero overhead
                // when none declared: the action is invoked directly, exactly as before.
                $middlewares = $this->resolveRouteMiddleware(
                    $middlewareStack->append($this->attributeMiddlewareIds($controllerInstance, $method)),
                );

                if ($middlewares === []) {
                    $action['cache'] = $cache;
                    $response = $controllerInstance->{$method}(...$args);
                } else {
                    $response = $this->runRouteMiddleware(
                        $middlewares,
                        $symfonyRequest,
                        static function () use ($controllerInstance, $method, $args, $cache, &$action): Response {
                            $action['cache'] = $cache;

                            return self::controllerResponse($controllerInstance->{$method}(...$args));
                        },
                    );
                }
            }

            // The built-in view: an array, a JsonSerializable or any other
            // object becomes a JsonResponse; null and a scalar are refused.
            $response = self::controllerResponse($response);

            // A 302 redirect from an unsafe method breaks the stock Inertia
            // client — upgrade it to 303 so the client re-GETs the destination.
            return $this->enforceInertiaRedirect($symfonyRequest, $response);
        } catch (Throwable $throwable) {
            if (!$catch) {
                throw ThrowableResponseMapper::escaping($throwable);
            }

            // Peel the bus wrapper first, then map by type (typed status).
            return $this->mapThrowable(ThrowableResponseMapper::unwrap($throwable), $symfonyRequest, $isJson);
        }
    }

    /**
     * Resolve the effective #[Auth] attribute for an action.
     *
     * PHP does not inherit attributes, so the kernel collects every #[Auth] on
     * the action's effective path: the executed method and its prototypes (the
     * same method on each ancestor and in each trait, aliases included), the
     * concrete class, its ancestors, and the traits of all of them, nested
     * traits included. Then:
     *  - opt-out: `login: false` counts only when declared in the body of the
     *    concrete class, on the class or on a method the concrete class declares.
     *    A valid opt-out on that method wins; a valid opt-out on the class wins
     *    only when no declaration of the action (the executed method or any of
     *    its prototypes) protects it. Any other opt-out (ancestor, trait,
     *    inherited method) is ignored;
     *  - protection is joined: login is required if any declaration requires it,
     *    capabilities and requirements are the union of all of them. Each
     *    requirement carries the scope of the declaration that brought it in
     *    `declarationScope()` (null where that declaration set none), never in
     *    its options, so an ancestor's capability keeps its scope;
     *    the joined `context` and `instanceId` (the string surface) come from the
     *    nearest declaration that sets them (method-level before class-level,
     *    concrete before ancestors).
     * An #[Auth] on an interface is refused with a LogicException instead of
     * being ignored. Null when no protection applies.
     *
     * @throws LogicException when an implemented interface declares #[Auth]
     */
    private function resolveAuth(object|string $controller, string $method): ?Auth
    {
        $this->refuseInterfaceAttribute($controller, $method, Auth::class);

        $class = new ReflectionClass($controller);
        $methods = $this->methodPrototypes($class, $method);
        $classes = $this->classLineage($class);

        // Opt-out, only when explicit in the concrete class body. On the executed
        // method declared there it wins outright.
        $methodProtects = false;

        foreach ($methods as $declaration) {
            foreach ($declaration->getAttributes(Auth::class) as $attribute) {
                $auth = $attribute->newInstance();

                if (!$auth->login && $this->declaredInBody($declaration, $class)) {
                    return $auth;
                }

                $methodProtects = $methodProtects || $auth->login;
            }
        }

        // On the concrete class it wins only when no declaration of the action
        // (the executed method or any of its prototypes) protects it.
        if (!$methodProtects) {
            foreach ($class->getAttributes(Auth::class) as $attribute) {
                $auth = $attribute->newInstance();

                if (!$auth->login) {
                    return $auth;
                }
            }
        }

        // Protection, joined over the whole path, nearest first.
        $attributes = [];

        foreach ([...$methods, ...$classes] as $declaration) {
            foreach ($declaration->getAttributes(Auth::class) as $attribute) {
                if ($attribute->newInstance()->login) {
                    $attributes[] = $attribute;
                }
            }
        }

        return $attributes === [] ? null : $this->joinAuth($attributes);
    }

    /**
     * Join protecting #[Auth] declarations, nearest first: login required, the
     * union of capabilities and requirements, and the nearest declared context
     * and instance id.
     *
     * @param non-empty-list<ReflectionAttribute<Auth>> $attributes
     */
    private function joinAuth(array $attributes): Auth
    {
        $requirements = [];
        $context = null;
        $instanceId = null;

        foreach ($attributes as $attribute) {
            $auth = $attribute->newInstance();
            $arguments = $attribute->getArguments();

            $declaresContext = array_key_exists('context', $arguments) || array_key_exists(2, $arguments);
            $declaresInstanceId = array_key_exists('instanceId', $arguments) || array_key_exists(3, $arguments);

            // Each requirement carries the scope of the declaration that brought
            // it, apart from its options; the attribute defaults are not a
            // declared scope. Any scope the requirement claimed is replaced.
            $scope = new DeclarationScope(
                $declaresContext ? $auth->context : null,
                $declaresInstanceId ? $auth->instanceId : null,
            );

            foreach ($auth->requirements as $requirement) {
                $scoped = $requirement->withDeclarationScope($scope);
                $requirements[$this->requirementIdentity($scoped)] ??= $scoped;
            }

            if ($context === null && $declaresContext) {
                $context = $auth->context;
            }

            if ($instanceId === null && $declaresInstanceId) {
                $instanceId = $auth->instanceId;
            }
        }

        return new Auth(
            login: true,
            context: $context ?? 'system',
            instanceId: $instanceId ?? 0,
            requirements: array_values($requirements),
        );
    }

    /**
     * A stable identity for a capability requirement, used to de-duplicate the union.
     */
    private function requirementIdentity(CapabilityRequirement $requirement): string
    {
        $definition = $requirement->definition;

        return serialize([
            $requirement->key(),
            $requirement->reference?->host,
            $requirement->definitionClass ?? ($definition instanceof CapabilityDefinitionInterface ? $definition::class : null),
            $definition?->capabilityOptions(),
            $requirement->options,
            $requirement->declarationScope(),
        ]);
    }

    /**
     * The OSS `#[Auth]` gate.
     *
     * When the matched action requires login AND an {@see AuthenticatorInterface}
     * is bound in the container, deny unauthenticated access:
     *  - Inertia request → 409 + `X-Inertia-Location` (client does a full visit to login)
     *  - JSON/XHR API     → throws {@see MiddagAuthenticationException} (401)
     *  - browser visit    → 303 redirect to the authenticator's login path
     *
     * When no authenticator is bound the gate is inert and returns null, so
     * host-delegated auth (Moodle/WordPress, which wire `setRequireLogin()` to
     * platform checks) is entirely unaffected. Returns null whenever access is
     * allowed (public route, already authenticated, or no OSS authenticator).
     */
    private function guardAuthenticatedAccess(ControllerInterface $controller, string $method, Request $request, bool $isJson): ?Response
    {
        $auth = $this->resolveAuth($controller, $method);

        if (!$auth instanceof Auth || !$auth->login) {
            return null;
        }

        if (!$this->container->has(AuthenticatorInterface::class)) {
            return null;
        }

        $authenticator = $this->container->get(AuthenticatorInterface::class);

        if (!$authenticator instanceof AuthenticatorInterface || $authenticator->check()) {
            return null;
        }

        if ($request->headers->get('X-Inertia')) {
            return new Response('', Response::HTTP_CONFLICT, ['X-Inertia-Location' => $authenticator->loginPath()]);
        }

        if ($isJson) {
            throw new MiddagAuthenticationException('Authentication required.');
        }

        return new RedirectResponse($authenticator->loginPath(), Response::HTTP_SEE_OTHER);
    }

    /**
     * Resolve the exception renderer.
     *
     * Prefers an explicitly injected renderer, then a container-bound
     * {@see ExceptionRendererInterface} (so adapters can theme error pages
     * without touching kernel construction), and finally the OSS default that
     * preserves the framework's JSON envelope and debug page. The default gets
     * the container's {@see LoggerInterface} when one is bound.
     */
    private function exceptionRenderer(): ExceptionRendererInterface
    {
        if ($this->exceptionRenderer instanceof ExceptionRendererInterface) {
            return $this->exceptionRenderer;
        }

        if ($this->container->has(ExceptionRendererInterface::class)) {
            $bound = $this->container->get(ExceptionRendererInterface::class);

            if ($bound instanceof ExceptionRendererInterface) {
                return $bound;
            }
        }

        $logger = null;

        try {
            if ($this->container->has(LoggerInterface::class)) {
                $logger = $this->container->get(LoggerInterface::class);
            }
        } catch (Throwable) {
            // A broken logger binding must not turn the error page into another error.
        }

        return $logger instanceof LoggerInterface
            ? new DefaultExceptionRenderer($this->debug, $logger)
            : new DefaultExceptionRenderer($this->debug);
    }

    /**
     * Map an already-unwrapped throwable to an HTTP response.
     *
     * MiddagValidationException is matched first (kept in the kernel for its
     * field-level error map and flash redirect); everything else goes through
     * the mapping {@see ThrowableResponseMapper} shares with
     * {@see StandaloneKernel}: typed MiddagExceptions map to their declared
     * status, HttpFoundation request exceptions to a 400 Bad Request, routing
     * exceptions to a 404 or a 405 with Allow as in Symfony's RouterListener,
     * Symfony HTTP exceptions to their own status and headers, and anything
     * else to a 500. Body construction is delegated to the resolved
     * {@see ExceptionRendererInterface}.
     */
    private function mapThrowable(Throwable $throwable, Request $request, bool $isJson): Response
    {
        if ($throwable instanceof MiddagValidationException) {
            return $this->createValidationResponse($throwable, $request, $isJson);
        }

        return ThrowableResponseMapper::map($throwable, $request, $isJson, $this->exceptionRenderer());
    }

    /**
     * Build the response for a failed validation.
     *
     * JSON/XHR/API clients get a 422 with the error envelope plus the
     * field-level error map (`{success: false, error: 'validation_failed',
     * message, errors: {field: …}}`, each structured message in the ui
     * `FieldMessage` shape), consumed by API clients directly. It is the
     * framework's own shape, not RFC 9457 problem details.
     *
     * Browser/Inertia clients complete the post-redirect-get loop when a
     * {@see FlashBag} is bound: the errors are flashed to the session as a ui
     * `FormErrors` and the request is redirected back (303), where
     * {@see ShareFlashMiddleware} re-shares them as the `errors` prop for
     * `useForm().errors`. With no flash store bound the kernel falls back to
     * the 422, the platform-agnostic contract, valid for stateless API hosts.
     */
    private function createValidationResponse(MiddagValidationException $exception, Request $request, bool $isJson): Response
    {
        $serializer = new ValidationErrorSerializer($this->resolveTranslator());

        // Inertia error bags: the originating request may scope its form to a
        // named bag (X-Inertia-Error-Bag) so the client's useForm(bag) reads
        // its own errors. Absent the header the shape stays flat (the common
        // single-form / API case).
        $header = $request->headers->get('X-Inertia-Error-Bag');
        $errorBag = is_string($header) && $header !== '' ? $header : null;

        $flash = $this->container->has(FlashBag::class) ? $this->container->get(FlashBag::class) : null;

        if (!$isJson && $flash instanceof FlashBag) {
            // The FlashBag keeps the bag name next to the map; the next request
            // reads it back as FormErrorBags (bag) or FormErrors (no bag).
            $flash->setErrors($serializer->formErrors($exception->errors()), $errorBag);
            $flash->add('error', $exception->getMessage());

            return new RedirectResponse($request->headers->get('referer') ?: '/', Response::HTTP_SEE_OTHER);
        }

        // The 422 body sits outside the ui schemas; a request that named a bag
        // gets its field map nested under the bag name here.
        $errors = $serializer->serialize($exception->errors());

        return new JsonResponse(
            ErrorEnvelope::body(ErrorEnvelope::VALIDATION_FAILED, $exception->getMessage())
            + ['errors' => $errorBag !== null ? [$errorBag => $errors] : $errors],
            $exception->getStatusCode(),
        );
    }

    private function resolveTranslator(): TranslatorInterface
    {
        if ($this->container->has(TranslatorInterface::class)) {
            $candidate = $this->container->get(TranslatorInterface::class);

            if ($candidate instanceof TranslatorInterface) {
                return $candidate;
            }
        }

        return new FallbackTranslator();
    }

    /**
     * Upgrade a 301/302 redirect to 303 for unsafe-method Inertia responses.
     *
     * The Inertia client requires `303 See Other` after POST/PUT/PATCH/DELETE so
     * it re-issues the follow-up as GET; a stock 302 — or a 301, which is also
     * cacheable — would otherwise replay the unsafe method. {@see InertiaAdapter::redirect()}
     * already emits 303, but a controller using a plain 301/302 redirect helper
     * would break the client, so the kernel enforces it (matching Inertia v3,
     * which promotes both 301 and 302). No-op for non-Inertia requests, safe
     * methods, and non-redirect (≠ 301/302) responses.
     */
    private function enforceInertiaRedirect(Request $request, Response $response): Response
    {
        if ($request->headers->get('X-Inertia') === null) {
            return $response;
        }

        if (!in_array($request->getMethod(), ['POST', 'PUT', 'PATCH', 'DELETE'], true)) {
            return $response;
        }

        if (in_array($response->getStatusCode(), [Response::HTTP_MOVED_PERMANENTLY, Response::HTTP_FOUND], true)) {
            $response->setStatusCode(Response::HTTP_SEE_OTHER);
        }

        return $response;
    }

    /**
     * The response-finalization stage, run on every response handleSymfony()
     * returns (success, auth gate, validation, mapped error, preflight), as
     * Symfony's `kernel.response` listeners run on responses built from
     * exceptions too: `Vary: X-Inertia`, then the action's `#[Cors]` headers,
     * then its `#[Cache]` headers.
     *
     * @param null|array{controller: object|string, method: string, cache: list<Cache>} $action
     */
    private function finalizeResponse(Request $request, Response $response, ?array $action): void
    {
        // Whether the controller made the response vary, read before the kernel
        // adds its own entries: #[Cache] adds its `vary` only when it did not.
        // The X-Inertia entry is the kernel's (and InertiaResponse's), and a
        // lone Accept-Language counts only without `_vary_by_language`, as in
        // Symfony's CacheAttributeListener.
        $vary = array_values(array_diff($response->getVary(), ['X-Inertia']));
        $hasVary = ['Accept-Language'] === $vary ? !$request->attributes->get('_vary_by_language') : $vary !== [];

        // Every kernel-emitted response varies on X-Inertia, so a
        // shared cache/CDN never serves a document navigation a JSON page object
        // (or vice versa) for one URL. Covers the auth-gate 409, validation 303,
        // error pages and CORS preflight — not only the Inertia response path,
        // which sets its own Vary in InertiaResponse::toResponse().
        $this->applyInertiaVary($response);

        if (null === $action) {
            return;
        }

        CorsHeaderApplier::apply($action['controller'], $action['method'], $request, $response);
        CacheHeaderApplier::apply($action['cache'], $response, $hasVary);
    }

    /**
     * Ensure a response varies on the X-Inertia header.
     *
     * Appends `X-Inertia` to any existing Vary instead of clobbering it, so a
     * response already varying (e.g. on Accept-Encoding) keeps those entries and
     * is never double-added.
     */
    private function applyInertiaVary(Response $response): void
    {
        $vary = $response->getVary();

        if (!in_array('X-Inertia', $vary, true)) {
            $vary[] = 'X-Inertia';
            $response->setVary($vary);
        }
    }

    /**
     * Every declaration of $method on the effective path, nearest first: for
     * the concrete class and then each parent class, the method declared in that
     * class's body, then the method declared in each of its traits (nested
     * traits and aliases included).
     *
     * @param ReflectionClass<object> $class
     *
     * @return list<ReflectionMethod>
     */
    private function methodPrototypes(ReflectionClass $class, string $method): array
    {
        $found = [];

        for ($current = $class; $current instanceof ReflectionClass; $current = $current->getParentClass()) {
            if ($current->hasMethod($method)) {
                $declaration = $current->getMethod($method);

                // Read the method as its declaring class sees it, whether written
                // there or copied from a trait: the union is idempotent, so a
                // misjudged copy can only protect more, never less.
                if (strcasecmp($declaration->getDeclaringClass()->getName(), $current->getName()) === 0) {
                    $found[] = $declaration;
                }
            }

            array_push($found, ...$this->traitMethodPrototypes($current, $method));
        }

        return $found;
    }

    /**
     * Declarations of $method (or of the trait method aliased to it) in the
     * traits a class or trait uses, nested traits included.
     *
     * @param ReflectionClass<object> $class
     *
     * @return list<ReflectionMethod>
     */
    private function traitMethodPrototypes(ReflectionClass $class, string $method): array
    {
        $found = [];
        $aliases = $class->getTraitAliases();

        foreach ($class->getTraits() as $trait) {
            $names = [$method];

            foreach ($aliases as $alias => $original) {
                [$traitName, $originalMethod] = explode('::', $original, 2);

                if (strcasecmp($alias, $method) === 0 && strcasecmp($traitName, $trait->getName()) === 0) {
                    $names[] = $originalMethod;
                }
            }

            foreach (array_unique(array_map(strtolower(...), $names)) as $name) {
                if ($trait->hasMethod($name) && strcasecmp($trait->getMethod($name)->getDeclaringClass()->getName(), $trait->getName()) === 0) {
                    $found[] = $trait->getMethod($name);
                }
            }

            array_push($found, ...$this->traitMethodPrototypes($trait, $method));
        }

        return $found;
    }

    /**
     * The concrete class, its traits (nested included), then each parent class
     * and its traits, nearest first.
     *
     * @param ReflectionClass<object> $class
     *
     * @return list<ReflectionClass<object>>
     */
    private function classLineage(ReflectionClass $class): array
    {
        $found = [];

        for ($current = $class; $current instanceof ReflectionClass; $current = $current->getParentClass()) {
            $found[] = $current;
            array_push($found, ...$this->traitLineage($current));
        }

        return $found;
    }

    /**
     * The traits a class or trait uses, each followed by its own nested traits.
     *
     * @param ReflectionClass<object> $class
     *
     * @return list<ReflectionClass<object>>
     */
    private function traitLineage(ReflectionClass $class): array
    {
        $found = [];

        foreach ($class->getTraits() as $trait) {
            $found[] = $trait;
            array_push($found, ...$this->traitLineage($trait));
        }

        return $found;
    }

    /**
     * Whether a method is declared by the given class or trait itself: its
     * declaring class is that class, and it is not imported from any trait the
     * class uses (directly or under an alias). A method the class writes to
     * override a trait method is its own. Used only to validate an opt-out, so a
     * misjudged trait copy can only deny an opt-out, never drop protection.
     *
     * @param ReflectionClass<object> $class
     */
    private function declaredInBody(ReflectionMethod $method, ReflectionClass $class): bool
    {
        if (strcasecmp($method->getDeclaringClass()->getName(), $class->getName()) !== 0) {
            return false;
        }

        return !$this->importedFromTrait($method, $class);
    }

    /**
     * Whether $method, as the class sees it, is a trait method imported into the
     * class rather than one the class declares: the same function as a trait
     * method of that name, or of the method aliased to that name.
     *
     * @param ReflectionClass<object> $class
     */
    private function importedFromTrait(ReflectionMethod $method, ReflectionClass $class): bool
    {
        $candidates = [];

        foreach ($class->getTraitAliases() as $alias => $original) {
            if (strcasecmp($alias, $method->getName()) === 0) {
                [$traitName, $originalMethod] = explode('::', $original, 2);
                $candidates[] = [$traitName, $originalMethod];
            }
        }

        foreach ($class->getTraits() as $trait) {
            $candidates[] = [$trait->getName(), $method->getName()];
        }

        foreach ($candidates as [$traitName, $traitMethod]) {
            if (!method_exists($traitName, $traitMethod)) {
                continue;
            }

            $source = new ReflectionMethod($traitName, $traitMethod);

            // A trait method copied into the class keeps the trait's doc comment,
            // file and position; a method the class writes itself does not.
            if ($source->getFileName() === $method->getFileName()
                && $source->getStartLine() === $method->getStartLine()
                && $source->getEndLine() === $method->getEndLine()) {
                return true;
            }
        }

        return false;
    }

    /**
     * Refuse a protection attribute declared on an implemented interface. The
     * attribute targets classes, so PHP accepts it there, but the kernel never
     * reads interfaces: failing loudly beats a guard that is silently ignored.
     *
     * @param class-string $attribute
     *
     * @throws LogicException
     */
    private function refuseInterfaceAttribute(object|string $controller, string $method, string $attribute): void
    {
        foreach ((new ReflectionClass($controller))->getInterfaces() as $interface) {
            $onMethod = $interface->hasMethod($method) && $interface->getMethod($method)->getAttributes($attribute) !== [];

            if ($interface->getAttributes($attribute) !== [] || $onMethod) {
                throw new LogicException(sprintf(
                    'Interface %s declares #[%s], which the kernel does not read on interfaces; declare it on the controller class, a parent class or a trait.',
                    $interface->getName(),
                    (new ReflectionClass($attribute))->getShortName(),
                ));
            }
        }
    }

    /**
     * Read the middleware ids declared via #[Middleware] on an action.
     *
     * Class-level declarations come first (outermost), then method-level, each in
     * declaration order; the attribute is repeatable so several accumulate.
     * Both levels accumulate along the whole path, never replace: class-level
     * from the root ancestor down to the controller (traits included), then
     * method-level from the root ancestor's declaration of the action down to
     * the executed one (trait methods and aliases included). The same id is kept
     * once, at its outermost position; {@see RouteMiddlewareStack} owns the merge
     * with the route-default chain. An interface that declares #[Middleware] is
     * refused.
     *
     * @return list<string>
     */
    private function attributeMiddlewareIds(object $controller, string $method): array
    {
        $this->refuseInterfaceAttribute($controller, $method, Middleware::class);

        $class = new ReflectionClass($controller);

        // Root first: the lineage is nearest first, so it is walked in reverse.
        $declarations = [
            ...array_reverse($this->classLineage($class)),
            ...array_reverse($this->methodPrototypes($class, $method)),
        ];

        $ids = [];

        foreach ($declarations as $declaration) {
            foreach ($declaration->getAttributes(Middleware::class) as $attribute) {
                foreach ($attribute->newInstance()->middleware as $id) {
                    if (!in_array($id, $ids, true)) {
                        $ids[] = $id;
                    }
                }
            }
        }

        return $ids;
    }

    /**
     * Instantiate a route's effective middleware chain, outermost first.
     *
     * Each id is fetched from the container — falling back to a zero-argument
     * `new` when unregistered — and must implement {@see RouteMiddlewareInterface}.
     *
     * A declared middleware that cannot be resolved, or that does not honour the
     * contract, aborts the request naming both the route and the id. It is never
     * skipped: a middleware silently dropped from the chain is an auth/CSRF/rate-limit
     * guard silently removed, so the loud failure is the safe outcome.
     *
     * @return list<RouteMiddlewareInterface>
     *
     * @throws RuntimeException on an unresolvable or non-conforming middleware id
     */
    private function resolveRouteMiddleware(RouteMiddlewareStack $stack): array
    {
        $resolved = [];

        foreach ($stack->ids() as $id) {
            $instance = $this->container->has($id)
                ? $this->container->get($id)
                : (class_exists($id) ? new $id() : null);

            if ($instance === null) {
                throw new RuntimeException(sprintf(
                    'Route middleware "%s" declared on route "%s" cannot be resolved: it is neither bound in the container nor an existing class.',
                    $id,
                    $stack->routeName,
                ));
            }

            if (!$instance instanceof RouteMiddlewareInterface) {
                throw new RuntimeException(sprintf(
                    'Route middleware "%s" declared on route "%s" must implement %s, got %s.',
                    $id,
                    $stack->routeName,
                    RouteMiddlewareInterface::class,
                    get_debug_type($instance),
                ));
            }

            $resolved[] = $instance;
        }

        return $resolved;
    }

    /**
     * Compose the route-middleware chain around the action, outermost first.
     *
     * @param list<RouteMiddlewareInterface> $middlewares
     * @param callable(): Response           $action
     */
    private function runRouteMiddleware(array $middlewares, Request $request, callable $action): Response
    {
        $next = static fn (Request $request): Response => $action();

        foreach (array_reverse($middlewares) as $middleware) {
            $current = $next;
            $next = static fn (Request $request): Response => $middleware->process($request, $current);
        }

        return $next($request);
    }

    /**
     * The kernel's built-in `kernel.view`: turns what a controller or a route
     * closure returned into the response.
     *
     * A {@see Response} is the response. An array, a {@see JsonSerializable}
     * or any other object becomes a {@see JsonResponse} (an object without
     * `jsonSerialize()` is encoded through its public properties). Anything
     * else (null, a string, an int, a float, a bool) is a {@see LogicException},
     * as Symfony's HttpKernel throws when no `kernel.view` listener turned the
     * value into a response: a forgotten `return` is an error, never a 200
     * with `{}`.
     *
     * @throws LogicException when the value is neither a Response, an array nor an object
     */
    private static function controllerResponse(mixed $result): Response
    {
        if ($result instanceof Response) {
            return $result;
        }

        if (\is_array($result) || \is_object($result)) {
            return new JsonResponse($result);
        }

        $message = sprintf(
            'The controller must return a "%s" object, an array or an object, but it returned %s.',
            Response::class,
            null === $result ? 'null' : get_debug_type($result),
        );

        if (null === $result) {
            $message .= ' Did you forget to add a return statement somewhere in your controller?';
        }

        throw new LogicException($message);
    }

    /**
     * Builds a per-request method parameter resolver.
     *
     * Composes a {@see MethodParameterResolver} over the ordered
     * {@see MethodArgumentResolverInterface}
     * chain (RequestResolver, FormRequestResolver, FormResolver,
     * ValidatedDtoResolver, UidResolver, BackedEnumResolver, DateTimeResolver,
     * ContainerResolver, InertiaResolver, RouteParameterResolver), with
     * DefaultValueResolver as the fallback. The value resolvers come before
     * the container, as Symfony ranks them before its service resolver, so a
     * route value of an enum, date or uid type is never taken from the
     * container. It must be constructed per-request —
     * not fetched from the container — so that the request-bound resolvers
     * (RequestResolver, FormRequestResolver, FormResolver) receive the SAME $request
     * instance the kernel uses, including route params already populated in
     * $request->attributes.
     */
    private function buildParameterResolver(Request $request): MethodParameterResolver
    {
        return new MethodParameterResolver([
            new RequestResolver($request),
            new FormRequestResolver($this->container, $request),
            new FormResolver($this->container, $request),
            new ValidatedDtoResolver($request),
            new UidResolver(),
            new BackedEnumResolver(),
            new DateTimeResolver(),
            new ContainerResolver($this->container),
            new InertiaResolver($this->container),
            new RouteParameterResolver(),
        ]);
    }

    /**
     * Answer a CORS preflight for a route that carries `#[Cors]`.
     *
     * A preflight is an OPTIONS request with `Origin` and
     * `Access-Control-Request-Method`. The route is matched by path with the
     * requested method (the route itself does not accept OPTIONS); a route
     * condition sees the preflight's headers with the requested method. Its
     * action's `#[Cors]` (method, then class) shapes a 204 with no body. Returns
     * `null` for anything else (no preflight, no matching route, no `#[Cors]`),
     * so the request goes through normal matching. A path the actual request
     * would only reach through a redirect (another scheme, or a trailing slash
     * that differs from the route) is no match: the route's scheme and path
     * restrictions hold for the preflight as for the actual request.
     */
    private function buildCorsPreflightResponse(Request $request): ?Response
    {
        $origin = $request->headers->get('Origin');
        $requested = strtoupper(trim((string) $request->headers->get('Access-Control-Request-Method', '')));

        if ('OPTIONS' !== $request->getRealMethod() || null === $origin || '' === $origin
            || 1 !== preg_match('/^[!#$%&\'*+.^_`|~0-9A-Z-]+$/', $requested)) {
            return null;
        }

        // Route conditions see a copy of the preflight with the requested
        // method: `request` carries the preflight's headers, and both
        // `request.getMethod()` and `context.getMethod()` give the method the
        // actual request will use.
        $probe = $request->duplicate();
        $probe->setMethod($requested);

        $previousMethod = $this->context->getMethod();
        $this->context->setMethod($requested);

        try {
            $parameters = (new RedirectingUrlMatcher($this->routes, $this->context))->matchRequest($probe);
        } catch (MethodNotAllowedException|ResourceNotFoundException) {
            return null;
        } finally {
            $this->context->setMethod($previousMethod);
        }

        // For GET and HEAD, Symfony's matcher answers a path that differs only
        // by its scheme or trailing slash with a redirect. The actual request
        // would get a 301 there, not the route, so the preflight is no match.
        if (isset($parameters[RedirectingUrlMatcher::REDIRECT_URL])) {
            return null;
        }

        $target = $this->corsTarget($parameters['_controller'] ?? null);
        $cors = null === $target ? null : CorsHeaderApplier::resolve($target[0], $target[1]);

        if (!$cors instanceof Cors) {
            return null;
        }

        $response = new Response('', Response::HTTP_NO_CONTENT);
        CorsHeaderApplier::applyPreflight($cors, $requested, $request, $response);

        return $response;
    }

    /**
     * The class (or service instance) and method whose `#[Cors]` governs a
     * matched `_controller`, without running it. A class is reflected by name;
     * only a service id that is not a class is fetched from the container. A
     * closure counts only when the dispatch routes it as a controller action.
     *
     * @return null|array{0: object|string, 1: string}
     */
    private function corsTarget(mixed $controller): ?array
    {
        if (is_string($controller)) {
            $controller = str_contains($controller, '::') ? explode('::', $controller, 2) : [$controller, '__invoke'];
        } elseif ($controller instanceof Closure) {
            // Only a closure the dispatch routes as [controller, action] (see
            // routeClosure()) has an action whose attributes apply.
            $function = new ReflectionFunction($controller);
            $bound = $function->getClosureThis();
            $name = $function->getName();
            $named = !str_starts_with($name, '{closure') || $this->answersName($bound, $function->getClosureScopeClass(), $name);
            $controller = $named && $bound instanceof ControllerInterface ? [$bound, $name] : null;
        } elseif (is_object($controller)) {
            $controller = [$controller, '__invoke'];
        }

        if (!is_array($controller) || !isset($controller[0], $controller[1]) || !is_string($controller[1])) {
            return null;
        }

        $target = $controller[0];

        if (is_string($target) && !class_exists($target)) {
            $target = $this->container->has($target) ? $this->container->get($target) : null;
        }

        if ((!is_object($target) && !is_string($target))
            || (!method_exists($target, $controller[1]) && !method_exists($target, '__call'))) {
            return null;
        }

        return [$target, $controller[1]];
    }

    /**
     * Resolves the controller into a callable.
     *
     * Supports service IDs (strings) or direct callables.
     * Also injects the Container and Request when the controller implements
     * {@see ControllerInterface} (the AbstractController family).
     *
     * @return array{0: object, 1: string}|callable
     *
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     */
    private function resolveController(mixed $controller, Request $request): array|callable
    {
        // Normalize "Fqcn::method" string to ["Fqcn", "method"] tuple.
        if (is_string($controller) && str_contains($controller, '::')) {
            $parts = explode('::', $controller, 2);
            if (count($parts) === 2 && $parts[0] !== '' && $parts[1] !== '') {
                $controller = [$parts[0], $parts[1]];
            }
        }

        // Case: Controller defined as ["service.id", "method"]
        if (is_array($controller) && is_string($controller[0]) && $this->container->has($controller[0])) {
            $instance = $this->container->get($controller[0]);

            // Setter Injection for Container-Aware controllers
            if ($instance instanceof ControllerInterface) {
                $instance->setContainer($this->container);
                $instance->setRequest($request);
            }
            $controller[0] = $instance;
        } elseif (is_array($controller) && is_string($controller[0]) && is_a($controller[0], ControllerInterface::class, true)) {
            // A controller class the container does not hold is still built, so
            // the route's #[Auth] and the preHandle() lifecycle apply to it; a
            // static action called on the class name would skip both.
            $controller[0] = $this->buildUnregisteredController($controller[0], $request);
        }

        if (!is_callable($controller)) {
            throw new RuntimeException('Invalid controller or service not found: ' . var_export($controller, true));
        }

        return $controller;
    }

    /**
     * Decide how a closure handler is dispatched.
     *
     * A closure counts as named (a first-class callable of a method) unless its
     * name starts with "{closure" and its bound object or scope cannot answer
     * that name (no such method, no __call or __callStatic).
     * - A named closure bound to a controller (one of its actions, answered by a
     *   real method or by __call) is returned as [controller, action], so it
     *   takes the controller path with the method's own attributes.
     * - Any other closure that declares #[Auth] or #[Middleware] is refused:
     *   closures are not gated, so the declaration would be silently ignored.
     * - A named closure whose scope is a controller (static actions,
     *   __callStatic), or whose scope or bound object declares #[Auth]
     *   anywhere on its path, is refused.
     * - Any other closure (an anonymous function) is returned unchanged.
     *
     * @return array{ControllerInterface, string}|Closure
     *
     * @throws LogicException
     */
    private function routeClosure(Closure $closure, Request $request): array|Closure
    {
        $function = new ReflectionFunction($closure);
        $name = $function->getName();
        $bound = $function->getClosureThis();
        $scope = $function->getClosureScopeClass();
        $named = !str_starts_with($name, '{closure') || $this->answersName($bound, $scope, $name);

        // (a) A named closure bound to a controller is one of its actions.
        if ($named && $bound instanceof ControllerInterface) {
            $bound->setContainer($this->container);
            $bound->setRequest($request);

            return [$bound, $name];
        }

        // (c) Closures are not gated: protection declared on one is refused.
        if ($function->getAttributes(Auth::class) !== [] || $function->getAttributes(Middleware::class) !== []) {
            throw new LogicException('A closure handler declares #[Auth] or #[Middleware], but closures are not gated; protect the route with middleware.');
        }

        // (b) A named closure of a controller class, or under #[Auth], is refused.
        $guarded = $named && (
            ($scope instanceof ReflectionClass && ($scope->implementsInterface(ControllerInterface::class) || $this->declaresAnyAuth($scope->getName(), $name)))
            || (is_object($bound) && $this->declaresAnyAuth($bound, $name))
        );

        if ($guarded) {
            throw new LogicException(sprintf(
                'Closure of %s::%s() cannot pass the #[Auth] gate; route it as [object, method] on a %s instance or protect the route with middleware.',
                $scope instanceof ReflectionClass ? $scope->getName() : (is_object($bound) ? $bound::class : 'unknown'),
                $name,
                ControllerInterface::class,
            ));
        }

        return $closure;
    }

    /**
     * Whether the closure's bound object or scope answers $name itself, by a
     * real method or by __call/__callStatic (so a "{closure}" name is not
     * proof of an anonymous function).
     *
     * @param null|ReflectionClass<object> $scope
     */
    private function answersName(?object $bound, ?ReflectionClass $scope, string $name): bool
    {
        $class = is_object($bound) ? new ReflectionClass($bound) : $scope;

        return $class instanceof ReflectionClass
            && ($class->hasMethod($name) || $class->hasMethod('__call') || $class->hasMethod('__callStatic'));
    }

    /**
     * Refuse a handler that is not a controller instance but declares #[Auth]:
     * the kernel can apply #[Auth] only to a controller, so running it would
     * skip the declared protection.
     *
     * @throws LogicException
     */
    private function refuseUncheckedHandler(object|string $handler, string $method): void
    {
        if (!$this->resolveAuth($handler, $method) instanceof Auth
            && !$this->declaresAnyAuth($handler, $method)) {
            return;
        }

        throw new LogicException(sprintf(
            'Handler %s::%s() declares #[Auth] but is not a %s instance, so the kernel cannot apply it; make it a controller or protect the route with middleware.',
            is_object($handler) ? $handler::class : $handler,
            $method,
            ControllerInterface::class,
        ));
    }

    /**
     * Whether any #[Auth] (protection or opt-out) appears on the handler's path.
     */
    private function declaresAnyAuth(object|string $handler, string $method): bool
    {
        $class = new ReflectionClass($handler);

        foreach ([...$this->methodPrototypes($class, $method), ...$this->classLineage($class)] as $declaration) {
            if ($declaration->getAttributes(Auth::class) !== []) {
                return true;
            }
        }

        return false;
    }

    /**
     * Build a controller class that is not registered in the container.
     *
     * @param class-string<ControllerInterface> $class
     *
     * @throws RuntimeException when the class needs constructor arguments
     */
    private function buildUnregisteredController(string $class, Request $request): ControllerInterface
    {
        $reflection = new ReflectionClass($class);

        if (!$reflection->isInstantiable() || ($reflection->getConstructor()?->getNumberOfParameters() ?? 0) > 0) {
            throw new RuntimeException(sprintf('Controller %s is not in the container and has constructor parameters, so the kernel does not build it; register it in the container.', $class));
        }

        $instance = $reflection->newInstance();
        $instance->setContainer($this->container);
        $instance->setRequest($request);

        return $instance;
    }
}
