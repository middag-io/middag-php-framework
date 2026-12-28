<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

use Middag\Framework\Http\Auth\SessionAuthenticator;
use Middag\Framework\Http\Security\SessionCsrfTokenStorage;
use Middag\Framework\Http\Session\RequestSessionListener;
use Middag\Framework\Http\Session\SaveSessionListener;
use Middag\Framework\Http\Session\SessionRegenerationFailedException;
use Middag\Framework\Http\Session\SessionStorageFactory;
use Middag\Framework\Http\Session\SessionTarget;
use Symfony\Component\EventDispatcher\EventDispatcher;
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

// The Session is resolved BEFORE handle(): the stack is still empty, as when
// the authenticator or the CSRF token storage is built ahead of the kernel.
$stack = new RequestStack();
$factory = new SessionStorageFactory(SessionTarget::Standalone);
$session = $factory->createSession($stack);

$dispatcher = new EventDispatcher();
$dispatcher->addListener(KernelEvents::REQUEST, new RequestSessionListener($session), 128);
$dispatcher->addListener(KernelEvents::RESPONSE, new SaveSessionListener($session), -1001);

$path = $request->getPathInfo();
$authenticator = new SessionAuthenticator($session, new SessionCsrfTokenStorage($session));

$request->attributes->set('_controller', static function (Request $request) use ($path, $authenticator): Response {
    if ('/login' === $path || '/login-after-output' === $path || '/logout-after-output' === $path) {
        if ('/login' !== $path) {
            // The session is open, then headers are sent: from here on, so the id cannot be regenerated.
            $request->getSession()->start();
            echo 'output';
            flush();
        }

        try {
            '/logout-after-output' === $path ? $authenticator->logout() : $authenticator->login(7);
        } catch (SessionRegenerationFailedException) {
            return new Response('regeneration failed ' . ($authenticator->check() ? 'identity' : 'anonymous'));
        }

        return new Response('done ' . ($authenticator->check() ? 'identity' : 'anonymous'));
    }

    if ('/me' === $path) {
        return new Response((string) ($authenticator->id() ?? 'nobody'));
    }

    if ('/logout' === $path) {
        $authenticator->logout();

        return new Response('out');
    }

    $request->getSession()->set('seen', 1);

    return new Response('ok');
});

$kernel = new HttpKernel($dispatcher, new ControllerResolver(), $stack, new ArgumentResolver());
$response = $kernel->handle($request);
$response->send();
$kernel->terminate($request, $response);

return true;
