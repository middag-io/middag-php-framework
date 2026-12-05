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

use Middag\Framework\Http\EventListener\RateLimitListener;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;
use Symfony\Component\HttpKernel\HttpKernelInterface;

/**
 * @internal
 */
#[CoversClass(RateLimitListener::class)]
final class RateLimitListenerTest extends TestCase
{
    protected function tearDown(): void
    {
        Request::setTrustedProxies([], -1);
    }

    #[Test]
    public function aRequestOverTheLimitIs429WithRetryAfter(): void
    {
        $listener = $this->listener(2);

        $this->hit($listener, '203.0.113.5');
        $this->hit($listener, '203.0.113.5');

        try {
            $this->hit($listener, '203.0.113.5');
            self::fail('the third request is refused');
        } catch (TooManyRequestsHttpException $tooManyRequestsHttpException) {
            self::assertSame(429, $tooManyRequestsHttpException->getStatusCode());
            self::assertGreaterThanOrEqual(1, (int) $tooManyRequestsHttpException->getHeaders()['Retry-After']);
        }

        $this->hit($listener, '203.0.113.6');
        $this->addToAssertionCount(1);
    }

    #[Test]
    public function twoAddressesInOneIpv6Slash64ShareAKey(): void
    {
        $listener = $this->listener(1);
        $this->hit($listener, '2001:db8:1:2::1');

        $this->expectException(TooManyRequestsHttpException::class);
        $this->hit($listener, '2001:db8:1:2:ffff::9');
    }

    #[Test]
    public function theKeyFollowsTheTrustedClientIp(): void
    {
        Request::setTrustedProxies(['10.0.0.1'], Request::HEADER_X_FORWARDED_FOR);
        $listener = $this->listener(1);

        $this->hit($listener, '10.0.0.1', ['X-Forwarded-For' => '198.51.100.1']);
        $this->hit($listener, '10.0.0.1', ['X-Forwarded-For' => '198.51.100.2']);

        $this->expectException(TooManyRequestsHttpException::class);
        $this->hit($listener, '10.0.0.1', ['X-Forwarded-For' => '198.51.100.1']);
    }

    #[Test]
    public function aSubRequestIsNotCounted(): void
    {
        $listener = $this->listener(1);
        $kernel = $this->createStub(HttpKernelInterface::class);

        foreach ([1, 2, 3] as $ignored) {
            $listener(new RequestEvent($kernel, Request::create('/', server: ['REMOTE_ADDR' => '203.0.113.9']), HttpKernelInterface::SUB_REQUEST));
        }

        $this->hit($listener, '203.0.113.9');
        $this->addToAssertionCount(1);
    }

    private function listener(int $limit): RateLimitListener
    {
        return new RateLimitListener(RateLimitListener::createFactory($limit, '1 minute', new ArrayAdapter()));
    }

    /**
     * @param array<string, string> $headers
     */
    private function hit(RateLimitListener $listener, string $remote, array $headers = []): void
    {
        $request = Request::create('/', server: ['REMOTE_ADDR' => $remote]);

        foreach ($headers as $name => $value) {
            $request->headers->set($name, $value);
        }

        $listener(new RequestEvent($this->createStub(HttpKernelInterface::class), $request, HttpKernelInterface::MAIN_REQUEST));
    }
}
