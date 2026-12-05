<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Http\EventListener;

use Middag\Framework\Http\EventListener\SecurityHeadersListener;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;

/**
 * @internal
 */
#[CoversClass(SecurityHeadersListener::class)]
final class SecurityHeadersListenerTest extends TestCase
{
    #[Test]
    public function theDefaultsSetNosniffFrameAncestorsFrameOptionsAndReferrerPolicy(): void
    {
        $response = $this->respond(new SecurityHeadersListener(), 'http://app.test/');

        self::assertSame('nosniff', $response->headers->get('X-Content-Type-Options'));
        self::assertSame("frame-ancestors 'self'", $response->headers->get('Content-Security-Policy'));
        self::assertSame('SAMEORIGIN', $response->headers->get('X-Frame-Options'));
        self::assertSame('strict-origin-when-cross-origin', $response->headers->get('Referrer-Policy'));
        self::assertFalse($response->headers->has('Strict-Transport-Security'), 'no HSTS over http');
    }

    #[Test]
    public function frameOptionsFollowTheAncestorList(): void
    {
        self::assertSame('DENY', $this->respond(new SecurityHeadersListener(["'none'"]), 'http://app.test/')->headers->get('X-Frame-Options'));

        $other = $this->respond(new SecurityHeadersListener(["'self'", 'https://partner.test']), 'http://app.test/');
        self::assertFalse($other->headers->has('X-Frame-Options'), 'the CSP governs any other list');
        self::assertSame("frame-ancestors 'self' https://partner.test", $other->headers->get('Content-Security-Policy'));
    }

    #[Test]
    public function hstsOnlyOnASecureRequestOutsideDebugAndNeverWithSubdomains(): void
    {
        self::assertSame('max-age=31536000', $this->respond(new SecurityHeadersListener(), 'https://app.test/')->headers->get('Strict-Transport-Security'));
        self::assertFalse($this->respond(new SecurityHeadersListener(debug: true), 'https://app.test/')->headers->has('Strict-Transport-Security'));
        self::assertFalse($this->respond(new SecurityHeadersListener(hstsMaxAge: null), 'https://app.test/')->headers->has('Strict-Transport-Security'));
    }

    #[Test]
    public function aHeaderTheResponseCarriesIsNeverOverwritten(): void
    {
        $response = new Response();
        $response->headers->set('Content-Security-Policy', "default-src 'self'");
        $response->headers->set('X-Frame-Options', 'DENY');

        $this->respond(new SecurityHeadersListener(), 'http://app.test/', $response);

        self::assertSame("default-src 'self'", $response->headers->get('Content-Security-Policy'));
        self::assertSame('DENY', $response->headers->get('X-Frame-Options'));
    }

    private function respond(SecurityHeadersListener $listener, string $uri, Response $response = new Response()): Response
    {
        $kernel = $this->createStub(HttpKernelInterface::class);
        $listener(new ResponseEvent($kernel, Request::create($uri), HttpKernelInterface::MAIN_REQUEST, $response));

        return $response;
    }
}
