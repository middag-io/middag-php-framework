<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Http\Request;

use Middag\Framework\Http\Request\ExpectsJson;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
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

    /**
     * @param array<string, string> $server
     */
    #[Test]
    #[DataProvider('programs')]
    public function aProgramThatAsksForJsonOrSendsItIsRecognised(string $method, array $server): void
    {
        self::assertTrue(ExpectsJson::check(Request::create('/', $method, server: ['HTTP_ACCEPT' => '*/*'] + $server, content: '{}')));
        self::assertTrue(ExpectsJson::check(Request::create('/', $method, server: $server, content: '{}')));
    }

    /**
     * @return iterable<string, array{string, array<string, string>}>
     */
    public static function programs(): iterable
    {
        yield 'sends JSON' => ['POST', ['CONTENT_TYPE' => 'application/json']];

        yield 'sends JSON with a charset' => ['PUT', ['CONTENT_TYPE' => 'application/json; charset=utf-8']];

        yield 'sends JSON of a format built on it' => ['PATCH', ['CONTENT_TYPE' => 'application/vnd.api+json']];
    }

    #[Test]
    public function aProgramThatAsksForAFormatBuiltOnJsonIsRecognised(): void
    {
        foreach (['application/problem+json', 'application/problem+json, */*;q=0.1', 'text/plain, application/problem+json', 'application/vnd.api+json', 'application/ld+json'] as $accept) {
            self::assertTrue(ExpectsJson::check(Request::create('/', server: ['HTTP_ACCEPT' => $accept])), $accept);
        }
    }

    #[Test]
    public function aPageOfABrowserIsNotAProgram(): void
    {
        $accept = 'text/html,application/xhtml+xml,application/xml;q=0.9,image/avif,image/webp,*/*;q=0.8';

        self::assertFalse(ExpectsJson::check(Request::create('/', server: ['HTTP_ACCEPT' => $accept])));

        foreach (['application/x-www-form-urlencoded', 'multipart/form-data; boundary=x', 'text/plain'] as $type) {
            self::assertFalse(ExpectsJson::check(Request::create('/', 'POST', server: ['HTTP_ACCEPT' => $accept, 'CONTENT_TYPE' => $type])), $type);
        }
    }

    #[Test]
    public function anInertiaVisitIsNeverJson(): void
    {
        self::assertFalse(ExpectsJson::check(Request::create('/', 'POST', server: ['HTTP_X_INERTIA' => 'true', 'CONTENT_TYPE' => 'application/json'], content: '{}')));

        $request = Request::create('/', 'GET', server: ['HTTP_X_INERTIA' => 'true', 'HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest', 'HTTP_ACCEPT' => 'application/json']);

        self::assertFalse(ExpectsJson::check($request));
    }
}
