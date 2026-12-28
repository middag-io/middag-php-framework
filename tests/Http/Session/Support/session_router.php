<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

use Middag\Framework\Http\Attribute\Csrf;
use Middag\Framework\Http\Inertia\XsrfCookieListener;
use Middag\Framework\Http\Security\AccessRequirementReader;
use Middag\Framework\Http\Security\CsrfTokenShareListener;
use Middag\Framework\Http\Security\CsrfTokenVerifierFactory;
use Middag\Framework\Http\Security\SessionCsrfTokenStorage;
use Middag\Framework\Http\Security\SymfonyCsrfTokenVerifier;
use Middag\Framework\Http\Session\RequestSessionListener;
use Middag\Framework\Http\Session\SaveSessionListener;
use Middag\Framework\Http\Session\SessionCacheControlListener;
use Middag\Framework\Http\Session\SessionStorageFactory;
use Middag\Framework\Http\Session\SessionTarget;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Controller\ArgumentResolver;
use Symfony\Component\HttpKernel\Controller\ControllerResolver;
use Symfony\Component\HttpKernel\HttpKernel;
use Symfony\Component\HttpKernel\KernelEvents;

require \dirname(__DIR__, 4) . '/vendor/autoload.php';

if (isset($_GET['https'])) {
    $_SERVER['HTTPS'] = 'on';
}

if (isset($_GET['trust'])) {
    Request::setTrustedProxies(['127.0.0.1'], Request::HEADER_X_FORWARDED_FOR | Request::HEADER_X_FORWARDED_PROTO);
}

$request = Request::createFromGlobals();
$path = $request->getPathInfo();

// The factory reads isSecure() from the request on this stack.
$factoryStack = new RequestStack();
$factoryStack->push($request);
$factory = new SessionStorageFactory(SessionTarget::Standalone, sessionLifetime: isset($_GET['lifetime']) ? (int) $_GET['lifetime'] : null);

if ('/ini' === $path) {
    $storage = $factory->create($factoryStack);
    $storage->start();

    $response = new JsonResponse([
        'cookie_httponly' => \ini_get('session.cookie_httponly'),
        'cookie_samesite' => \ini_get('session.cookie_samesite'),
        'cookie_secure' => \ini_get('session.cookie_secure'),
        'use_strict_mode' => \ini_get('session.use_strict_mode'),
        'use_only_cookies' => \ini_get('session.use_only_cookies'),
        'use_trans_sid' => \ini_get('session.use_trans_sid'),
        'gc_maxlifetime' => \ini_get('session.gc_maxlifetime'),
        'cache_limiter' => \ini_get('session.cache_limiter'),
        'class' => $storage::class,
    ]);
    $response->prepare($request)->send();

    return true;
}

$session = $factory->createSession($factoryStack);

$dispatcher = new EventDispatcher();
$dispatcher->addListener(KernelEvents::REQUEST, new RequestSessionListener($session), 128);
$dispatcher->addListener(KernelEvents::RESPONSE, new SaveSessionListener($session), -1001);
$dispatcher->addListener(KernelEvents::RESPONSE, new SessionCacheControlListener(), -1000);

// The CSRF listeners as CsrfServices registers them for the standalone
// composition: same classes, events and priorities (118, -90, -100). `/xsrf`
// uses the defaults; `?custom=1` passes the host's cookie path and SameSite.
$verifier = new SymfonyCsrfTokenVerifier(new CsrfTokenVerifierFactory(new SessionCsrfTokenStorage($session)));
$share = new CsrfTokenShareListener($verifier, new AccessRequirementReader());
$xsrf = isset($_GET['custom']) ? new XsrfCookieListener('/app', 'strict') : new XsrfCookieListener();

if (str_starts_with($path, '/xsrf')) {
    $dispatcher->addListener(KernelEvents::CONTROLLER, $share, 118);
    $dispatcher->addListener(KernelEvents::RESPONSE, $share->refresh(...), -90);
    $dispatcher->addListener(KernelEvents::RESPONSE, $xsrf, -100);
}

$request->attributes->set('_controller', '/xsrf-exempt' === $path
    ? #[Csrf(disabled: true)] static fn (): Response => new Response('exempt')
    : static function (Request $request) use ($path): Response {
        switch ($path) {
            case '/use':
                $request->getSession()->set('seen', $request->getSession()->get('seen', 0) + 1);

                return new Response('seen ' . $request->getSession()->get('seen'));

            case '/read':
                return new Response('seen ' . $request->getSession()->get('seen', 0));

            case '/xsrf':
                return new Response('xsrf');

            case '/public':
                $response = new Response('public');
                $response->setPublic();
                $response->setMaxAge(600);

                return $response;

            default:
                return new Response('plain');
        }
    });

$kernel = new HttpKernel($dispatcher, new ControllerResolver(), new RequestStack(), new ArgumentResolver());
$response = $kernel->handle($request);
$response->send();
$kernel->terminate($request, $response);

return true;
