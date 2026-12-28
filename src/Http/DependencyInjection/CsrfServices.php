<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Http\DependencyInjection;

use Middag\Framework\Http\HttpKernelFactory;
use Middag\Framework\Http\Inertia\XsrfCookieListener;
use Middag\Framework\Http\Security\AccessGate;
use Middag\Framework\Http\Security\CsrfTokenShareListener;
use Middag\Framework\Http\Security\CsrfTokenVerifierFactory;
use Middag\Framework\Http\Security\CsrfTokenVerifierInterface;
use Middag\Framework\Http\Security\SessionCsrfTokenStorage;
use Middag\Framework\Http\Security\SymfonyCsrfTokenVerifier;
use ReflectionClass;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\Session\SessionInterface;
use Symfony\Component\Security\Csrf\TokenStorage\ClearableTokenStorageInterface;

/**
 * Registers the CSRF services of the standalone composition (FW-021).
 *
 * The session registration calls it, because a bound session is what makes the
 * CSRF step apply ({@see AccessGate::csrfApplies()}). It registers:
 *
 * - {@see SessionCsrfTokenStorage} over the `SessionInterface` service, aliased
 *   to `ClearableTokenStorageInterface` (the authenticator rotates through it);
 * - {@see CsrfTokenVerifierFactory} and {@see SymfonyCsrfTokenVerifier}, the
 *   latter aliased to {@see CsrfTokenVerifierInterface} unless the composition
 *   already bound a verifier (a host's binding wins);
 * - {@see CsrfTokenShareListener} and {@see XsrfCookieListener}.
 *
 * It marks the session as bound with the parameter {@see self::SESSION_BOUND_PARAMETER},
 * which {@see AccessConfigurationPass} reads to give the gate its `$sessionBound`
 * and its verifier, whatever the order of the registrations.
 *
 * The session keys are options, with the standalone values as defaults, so a
 * host passes its plugin's keys without changing a class: the CSRF namespace
 * reads the parameter `middag.session.csrf_namespace` (default `_csrf`), and the
 * cookie of the `XSRF-TOKEN` reads `middag.session.cookie_path` (default `/`),
 * `middag.session.cookie_samesite` (default `lax`), `middag.session.cookie_domain`
 * (default none), `middag.session.cookie_secure` (default null: the request decides)
 * and `middag.session.xsrf_cookie_name` (default `XSRF-TOKEN`).
 *
 * @internal
 */
final class CsrfServices
{
    /** Set to `true` when a session is bound to the composition. */
    public const string SESSION_BOUND_PARAMETER = 'middag.session.bound';

    public const string NAMESPACE_PARAMETER = 'middag.session.csrf_namespace';

    public const string COOKIE_PATH_PARAMETER = 'middag.session.cookie_path';

    public const string COOKIE_SAMESITE_PARAMETER = 'middag.session.cookie_samesite';

    public const string COOKIE_DOMAIN_PARAMETER = 'middag.session.cookie_domain';

    public const string COOKIE_SECURE_PARAMETER = 'middag.session.cookie_secure';

    public const string XSRF_COOKIE_NAME_PARAMETER = 'middag.session.xsrf_cookie_name';

    public const string STORAGE_ID = 'middag.csrf.token_storage';

    public const string FACTORY_ID = 'middag.csrf.verifier_factory';

    public const string VERIFIER_ID = 'middag.csrf.verifier';

    private function __construct() {}

    public static function register(ContainerBuilder $container): void
    {
        $container->setParameter(self::SESSION_BOUND_PARAMETER, true);

        $container->register(self::STORAGE_ID, SessionCsrfTokenStorage::class)
            ->setArguments([
                new Reference(SessionInterface::class),
                $container->hasParameter(self::NAMESPACE_PARAMETER) ? '%' . self::NAMESPACE_PARAMETER . '%' : SessionCsrfTokenStorage::DEFAULT_NAMESPACE,
            ]);
        $container->setAlias(ClearableTokenStorageInterface::class, self::STORAGE_ID);

        $container->register(self::FACTORY_ID, CsrfTokenVerifierFactory::class)
            ->setArguments([new Reference(self::STORAGE_ID)]);

        if (!$container->has(CsrfTokenVerifierInterface::class)) {
            $container->register(self::VERIFIER_ID, SymfonyCsrfTokenVerifier::class)
                ->setArguments([new Reference(self::FACTORY_ID)]);
            $container->setAlias(CsrfTokenVerifierInterface::class, self::VERIFIER_ID);
        }

        // A bound session alone makes the step apply, so the share and cookie
        // listeners exist whenever this method runs.
        if (!AccessGate::csrfApplies(false, true)) {
            return;
        }

        self::listener($container, 'middag.listener.csrf_token_share', CsrfTokenShareListener::class, [
            new Reference(CsrfTokenVerifierInterface::class),
            new Reference(HttpKernelFactory::ACCESS_READER_ID),
            new Reference(HttpKernelFactory::ACCESS_GATE_ID),
        ]);
        self::listener($container, 'middag.listener.xsrf_cookie', XsrfCookieListener::class, [
            $container->hasParameter(self::COOKIE_PATH_PARAMETER) ? '%' . self::COOKIE_PATH_PARAMETER . '%' : '/',
            $container->hasParameter(self::COOKIE_SAMESITE_PARAMETER) ? '%' . self::COOKIE_SAMESITE_PARAMETER . '%' : 'lax',
            $container->hasParameter(self::COOKIE_DOMAIN_PARAMETER) ? '%' . self::COOKIE_DOMAIN_PARAMETER . '%' : null,
            $container->hasParameter(self::COOKIE_SECURE_PARAMETER) ? '%' . self::COOKIE_SECURE_PARAMETER . '%' : null,
            $container->hasParameter(self::XSRF_COOKIE_NAME_PARAMETER) ? '%' . self::XSRF_COOKIE_NAME_PARAMETER . '%' : XsrfCookieListener::COOKIE,
        ]);
    }

    /**
     * One `kernel.event_listener` tag per `#[AsEventListener]` of the class, so
     * the attribute stays the one source of event and priority.
     *
     * @param class-string $class
     * @param list<mixed>  $arguments
     */
    private static function listener(ContainerBuilder $container, string $id, string $class, array $arguments): void
    {
        $definition = $container->register($id, $class)->setArguments($arguments);

        foreach ((new ReflectionClass($class))->getMethods() as $method) {
            foreach ($method->getAttributes(AsEventListener::class) as $attribute) {
                $declared = $attribute->newInstance();
                $definition->addTag('kernel.event_listener', [
                    'event' => $declared->event,
                    'method' => $declared->method ?? $method->getName(),
                    'priority' => $declared->priority,
                ]);
            }
        }
    }
}
