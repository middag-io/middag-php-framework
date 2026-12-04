<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Http\Psr15;

use Middag\Framework\Http\Psr15\Psr15RequestHandler;
use Nyholm\Psr7\Factory\Psr17Factory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\HttpKernelInterface;

/**
 * The PSR-15 edge converts PSR-7 to HttpFoundation, calls the kernel as a main
 * request with `catch: true`, and converts the response back.
 *
 * @internal
 */
#[CoversClass(Psr15RequestHandler::class)]
final class Psr15RequestHandlerTest extends TestCase
{
    #[Test]
    public function theKernelIsCalledAsAMainRequestWithCatchTrue(): void
    {
        $kernel = new class implements HttpKernelInterface {
            public ?Request $request = null;

            public ?int $type = null;

            public ?bool $catch = null;

            public function handle(Request $request, int $type = self::MAIN_REQUEST, bool $catch = true): JsonResponse
            {
                [$this->request, $this->type, $this->catch] = [$request, $type, $catch];

                return new JsonResponse(['path' => $request->getPathInfo(), 'q' => $request->query->get('q')], 201, ['X-Edge' => 'yes']);
            }
        };

        $factory = new Psr17Factory();
        $psr = $factory->createServerRequest('GET', 'http://localhost/items?q=7');

        $response = (new Psr15RequestHandler($kernel))->handle($psr);

        self::assertSame(HttpKernelInterface::MAIN_REQUEST, $kernel->type);
        self::assertTrue($kernel->catch);
        self::assertSame('/items', $kernel->request?->getPathInfo());
        self::assertSame(201, $response->getStatusCode());
        self::assertSame('yes', $response->getHeaderLine('X-Edge'));
        self::assertSame(['path' => '/items', 'q' => '7'], json_decode((string) $response->getBody(), true));
    }

    #[Test]
    public function aStreamedResponseReachesThePsrEdgeBuffered(): void
    {
        $kernel = new class implements HttpKernelInterface {
            public function handle(Request $request, int $type = self::MAIN_REQUEST, bool $catch = true): StreamedResponse
            {
                return new StreamedResponse(static function (): void {
                    echo 'a';
                    echo 'b';
                });
            }
        };

        $response = (new Psr15RequestHandler($kernel))->handle((new Psr17Factory())->createServerRequest('GET', 'http://localhost/s'));

        self::assertSame('ab', (string) $response->getBody());
    }
}
