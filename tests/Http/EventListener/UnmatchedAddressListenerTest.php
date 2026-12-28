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

use Middag\Framework\Http\EventListener\UnmatchedAddressListener;
use Middag\Framework\Tests\Http\Support\KernelHarness;
use Monolog\Formatter\LineFormatter;
use Monolog\Handler\TestHandler;
use Monolog\Logger;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * @internal
 */
#[CoversClass(UnmatchedAddressListener::class)]
final class UnmatchedAddressListenerTest extends TestCase
{
    #[Test]
    #[TestWith(['GET', '/nowhere/tok3n-of-jane', 404, 'GET'])]
    #[TestWith(['PUT', '/reset/tok3n-of-jane', 405, 'PUT'])]
    public function theLogOfAnAddressWithNoRouteDoesNotHaveIt(string $method, string $path, int $status, string $says): void
    {
        $lines = new TestHandler();
        $request = Request::create($path, $method, server: ['HTTP_REFERER' => 'https://site.example/from/tok3n-of-jane', 'HTTP_ACCEPT' => 'application/json']);

        $response = $this->harness($lines)->handleRequest($request);

        self::assertSame($status, $response->getStatusCode());
        self::assertSame(405 === $status ? 'GET, POST' : null, $response->headers->get('Allow'));
        self::assertStringNotContainsString('No route found', (string) $response->getContent(), 'the client gets the text of the status, as before');
        self::assertCount(1, $lines->getRecords());

        $formatter = new LineFormatter(includeStacktraces: true);
        $line = $formatter->format($lines->getRecords()[0]);
        self::assertStringContainsString('No route found for this ' . $says . ' request', $line);
        self::assertStringNotContainsString('jane', $line);
    }

    #[Test]
    public function theTextThatAnActionWroteStays(): void
    {
        $lines = new TestHandler();

        $response = $this->harness($lines)->handleRequest(Request::create('/order', server: ['HTTP_ACCEPT' => 'application/json']));

        self::assertSame(404, $response->getStatusCode());
        self::assertStringContainsString('No such order.', $lines->getRecords()[0]->message);
        self::assertStringContainsString('No such order.', (string) $response->getContent());
    }

    private function harness(TestHandler $lines): KernelHarness
    {
        return KernelHarness::create()
            ->route('reset', '/reset/{token}', static fn (): Response => new Response('ok'), ['GET', 'POST'])
            ->route('order', '/order', static fn (): Response => throw new NotFoundHttpException('No such order.'), ['GET'])
            ->logger(new Logger('app', [$lines]))
            ->build();
    }
}
