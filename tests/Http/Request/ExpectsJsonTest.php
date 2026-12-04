<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Http\Request;

use Middag\Framework\Http\Request\ExpectsJson;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;

/**
 * One function decides whether a request expects JSON; an Inertia visit never does.
 *
 * @internal
 */
#[CoversClass(ExpectsJson::class)]
final class ExpectsJsonTest extends TestCase
{
    #[Test]
    public function xhrPreferredFormatAndRouteFormatDecideInOnePlace(): void
    {
        self::assertTrue(ExpectsJson::check(Request::create('/', 'GET', server: ['HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest'])));
        self::assertTrue(ExpectsJson::check(Request::create('/', 'GET', server: ['HTTP_ACCEPT' => 'application/json'])));

        $routeFormat = Request::create('/');
        $routeFormat->attributes->set('_format', 'json');
        self::assertTrue(ExpectsJson::check($routeFormat));

        self::assertFalse(ExpectsJson::check(Request::create('/', 'GET', server: ['HTTP_ACCEPT' => 'text/html'])));
        self::assertFalse(ExpectsJson::check(Request::create('/')));
    }

    #[Test]
    public function anInertiaVisitIsNeverJson(): void
    {
        $request = Request::create('/', 'GET', server: ['HTTP_X_INERTIA' => 'true', 'HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest', 'HTTP_ACCEPT' => 'application/json']);

        self::assertFalse(ExpectsJson::check($request));
    }
}
