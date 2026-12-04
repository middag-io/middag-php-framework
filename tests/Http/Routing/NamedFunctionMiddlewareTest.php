<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Http\Routing;

use LogicException;
use Middag\Framework\Http\Contract\AuthenticatorInterface;
use Middag\Framework\Http\Contract\CapabilityCheckerInterface;
use Middag\Framework\Http\Routing\ActionAttributeReader;
use Middag\Framework\Tests\Http\Support\KernelHarness;
use Middag\Framework\Tests\Http\Support\StubAuthenticator;
use Middag\Framework\Tests\Http\Support\StubCapabilityChecker;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * A `#[Middleware]` on a function would be ignored silently, because the
 * middleware listener reads only controller actions. A function routed by its
 * name is refused as a closure is.
 *
 * @internal
 */
#[CoversClass(ActionAttributeReader::class)]
final class NamedFunctionMiddlewareTest extends TestCase
{
    private const string FIXTURE_NAMESPACE = 'Middag\Framework\Tests\Http\Fixture\AccessReview\\';

    public static function setUpBeforeClass(): void
    {
        require_once __DIR__ . '/../Fixture/AccessReview/functions.php';
    }

    #[Test]
    public function aNamedFunctionThatDeclaresMiddlewareIsRefused(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('middlewareDeclaringFunction() declares #[Middleware]');

        (new ActionAttributeReader())->actionOf(self::FIXTURE_NAMESPACE . 'middlewareDeclaringFunction');
    }

    #[Test]
    public function aFirstClassCallableOfThatFunctionIsRefusedToo(): void
    {
        $this->expectException(LogicException::class);

        (new ActionAttributeReader())->actionOf((self::FIXTURE_NAMESPACE . 'middlewareDeclaringFunction')(...));
    }

    #[Test]
    public function theKernelRefusesTheFunctionRoutedByName(): void
    {
        $harness = KernelHarness::create()
            ->debug()
            ->route('target', '/target', self::FIXTURE_NAMESPACE . 'middlewareDeclaringFunction');
        $harness->service(AuthenticatorInterface::class, new StubAuthenticator(true));
        $harness->service(CapabilityCheckerInterface::class, new StubCapabilityChecker([]));

        $response = $harness->handle((new ServerRequest('GET', '/target'))->withHeader('Accept', 'application/json'));
        $body = json_decode((string) $response->getBody(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(500, $response->getStatusCode());
        self::assertSame(LogicException::class, $body['debug']['exception'] ?? null);
        self::assertStringNotContainsString('function body', (string) $response->getBody());
    }

    #[Test]
    public function aNamedFunctionWithoutMiddlewareHasNoAction(): void
    {
        self::assertNull((new ActionAttributeReader())->actionOf(self::FIXTURE_NAMESPACE . 'plainFunction'));
    }
}
