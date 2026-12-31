<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Http;

use LogicException;
use Middag\Framework\Http\Routing\RouteLoader;
use Middag\Framework\Tests\Http\Fixture\UnsupportedAttributeIsSignatureValidController;
use Middag\Framework\Tests\Http\Fixture\UnsupportedAttributeLockController;
use Middag\Framework\Tests\Http\Fixture\UnsupportedAttributeLockOnTheClassController;
use Middag\Framework\Tests\Http\Fixture\UnsupportedAttributeRateLimitController;
use Middag\Framework\Tests\Http\Fixture\UnsupportedAttributeSerializeController;
use Middag\Framework\Tests\Http\Routing\Support\ControllerServices;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpKernel\Attribute\IsSignatureValid;
use Symfony\Component\HttpKernel\Attribute\Lock;
use Symfony\Component\HttpKernel\Attribute\RateLimit;
use Symfony\Component\HttpKernel\Attribute\Serialize;
use Symfony\Component\Routing\RouteCollection;

/**
 * A Symfony controller attribute with no listener in this kernel would do
 * nothing, silently. The loader refuses it, naming the route, class and action.
 *
 * @internal
 */
#[CoversClass(RouteLoader::class)]
final class UnsupportedControllerAttributeTest extends TestCase
{
    /**
     * @param class-string $controller
     */
    #[Test]
    #[DataProvider('unsupported')]
    public function anAttributeWithNoListenerFailsTheLoad(string $controller, string $attribute): void
    {
        try {
            (new RouteLoader())->loadRoutes(new RouteCollection(), ControllerServices::builder($controller), $controller);
            self::fail('The load should fail.');
        } catch (LogicException $logicException) {
            $message = $logicException->getMessage();

            self::assertStringContainsString('#[' . $attribute . ']', $message);
            self::assertStringContainsString('not supported by this kernel', $message);
            self::assertStringContainsString('Route "unsupported"', $message);
            self::assertStringContainsString($controller . '::action()', $message);
        }
    }

    /**
     * @return iterable<string, array{class-string, string}>
     */
    public static function unsupported(): iterable
    {
        yield 'RateLimit' => [UnsupportedAttributeRateLimitController::class, RateLimit::class];

        yield 'Serialize' => [UnsupportedAttributeSerializeController::class, Serialize::class];

        yield 'IsSignatureValid' => [UnsupportedAttributeIsSignatureValidController::class, IsSignatureValid::class];

        yield 'Lock' => [UnsupportedAttributeLockController::class, Lock::class];

        yield 'Lock on the class' => [UnsupportedAttributeLockOnTheClassController::class, Lock::class];
    }
}
