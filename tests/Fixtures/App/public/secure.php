<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

use Middag\Framework\Http\Security\AccessDefault;
use Middag\Framework\Runtime\RateLimitPolicy;
use Middag\Framework\Runtime\SecurityHeaders;
use Middag\Framework\Runtime\SessionCookieOptions;
use Middag\Framework\Runtime\StandaloneApp;
use Middag\Framework\Tests\Fixtures\App\Module\ReportsModule;
use Middag\Framework\Tests\Fixtures\App\Support\GuestAuthenticator;
use Symfony\Component\HttpFoundation\Request;

require dirname(__DIR__, 4) . '/vendor/autoload.php';

// The example application with an authenticator and production settings. The
// test server picks the proxy trust and the rate limit through the environment.
$limit = (int) (getenv('FIXTURE_RATE_LIMIT') ?: 120);

// FIXTURE_COOKIE picks a non-default session cookie: `none` (cross-site, Secure)
// or `strict` (Secure forced, a domain and a lifetime), or `named-xsrf` (the
// XSRF cookie under another name).
$cookie = match (getenv('FIXTURE_COOKIE')) {
    'none' => new SessionCookieOptions(secure: true, sameSite: 'none'),
    'strict' => new SessionCookieOptions(lifetime: 3600, path: '/', domain: 'example.test', secure: true, sameSite: 'strict'),
    'named-xsrf' => new SessionCookieOptions(xsrfCookieName: 'BILLING-XSRF-TOKEN'),
    default => new SessionCookieOptions(),
};

// The test server speaks HTTP. FIXTURE_HTTPS=1 keeps the default of production,
// which sends a request in clear to https.
$headers = '1' === getenv('FIXTURE_HTTPS') ? new SecurityHeaders() : new SecurityHeaders(redirectToHttps: false);

StandaloneApp::create(
    projectDir: dirname(__DIR__),
    authenticator: new GuestAuthenticator(),
    debug: false,
    accessDefault: AccessDefault::RequireLogin,
    environment: 'prod',
    cookie: $cookie,
    trustedProxies: '1' === getenv('FIXTURE_TRUST_PROXY') ? ['127.0.0.1'] : [],
    trustedHosts: ['^127\.0\.0\.1$', '^localhost$'],
    modules: [ReportsModule::class],
    rateLimit: new RateLimitPolicy($limit),
    securityHeaders: $headers,
)->run(Request::createFromGlobals());
