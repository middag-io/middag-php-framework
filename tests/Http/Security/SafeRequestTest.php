<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Http\Security;

use Middag\Framework\Http\Security\SafeRequest;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use Symfony\Component\HttpFoundation\Request;

/**
 * FW-021: `SafeRequest::check()` as a host calls it directly. A request is safe
 * only when its method and its real method are both safe, so a method override
 * never turns an unsafe request into a safe one.
 *
 * @internal
 */
#[CoversClass(SafeRequest::class)]
final class SafeRequestTest extends TestCase
{
    protected function tearDown(): void
    {
        // Symfony has no public switch to turn the override off again.
        (new ReflectionProperty(Request::class, 'httpMethodParameterOverride'))->setValue(null, false);
    }

    #[Test]
    #[DataProvider('methods')]
    public function onlyTheSafeMethodsAreSafe(string $method, bool $safe): void
    {
        self::assertSame($safe, SafeRequest::check(Request::create('/orders', $method)));
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function methods(): iterable
    {
        foreach (['GET', 'HEAD', 'OPTIONS', 'TRACE', 'QUERY'] as $method) {
            yield $method => [$method, true];
        }

        foreach (['POST', 'PUT', 'PATCH', 'DELETE', 'CONNECT', 'PURGE'] as $method) {
            yield $method => [$method, false];
        }
    }

    #[Test]
    public function aPostOverriddenToASafeMethodIsNotSafe(): void
    {
        Request::enableHttpMethodParameterOverride();

        $request = Request::create('/orders', 'POST', ['_method' => 'OPTIONS']);

        // The overridden method reads as safe to Symfony; the real one is POST.
        self::assertSame('OPTIONS', $request->getMethod());
        self::assertTrue($request->isMethodSafe());
        self::assertFalse(SafeRequest::check($request));
    }

    #[Test]
    public function aPostOverriddenToAnUnsafeMethodStaysUnsafe(): void
    {
        Request::enableHttpMethodParameterOverride();

        $request = Request::create('/orders', 'POST', ['_method' => 'DELETE']);

        self::assertSame('DELETE', $request->getMethod());
        self::assertFalse(SafeRequest::check($request));
    }

    #[Test]
    public function aPostWithAnOverrideFieldButNoOverrideEnabledIsUnsafe(): void
    {
        $request = Request::create('/orders', 'POST', ['_method' => 'OPTIONS']);

        self::assertSame('POST', $request->getMethod());
        self::assertFalse(SafeRequest::check($request));
    }
}
