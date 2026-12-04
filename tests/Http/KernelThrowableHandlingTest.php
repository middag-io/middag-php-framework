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

use Error;
use Middag\Framework\Tests\Http\Support\KernelHarness;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;

/**
 * The kernel is built with `handleAllThrowables`: a PHP `Error` in a
 * controller (a type error, an undefined method) renders as the same 500
 * envelope as an exception, without its message unless debug is on, instead of
 * escaping the kernel.
 *
 * @internal
 */
#[CoversNothing]
final class KernelThrowableHandlingTest extends TestCase
{
    #[Test]
    public function anErrorInAControllerIsAServerErrorEnvelope(): void
    {
        $response = $this->harness(false)->handle($this->request());

        self::assertSame(500, $response->getStatusCode());

        $body = json_decode((string) $response->getBody(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('server_error', $body['error'] ?? null);
        self::assertStringNotContainsString('secret internals', (string) $response->getBody());
    }

    #[Test]
    public function theMessageIsShownOnlyWithDebug(): void
    {
        $response = $this->harness(true)->handle($this->request());

        self::assertSame(500, $response->getStatusCode());
        self::assertStringContainsString('secret internals', (string) $response->getBody());
    }

    #[Test]
    public function anErrorIsRethrownWhenTheKernelIsNotCatching(): void
    {
        $this->expectException(Error::class);

        $this->harness(false)->handleRequest(Request::create('/boom'), false);
    }

    private function harness(bool $debug): KernelHarness
    {
        return KernelHarness::create()
            ->debug($debug)
            ->route('boom', '/boom', static fn (): never => throw new Error('secret internals'));
    }

    private function request(): ServerRequest
    {
        return (new ServerRequest('GET', '/boom'))->withHeader('Accept', 'application/json');
    }
}
