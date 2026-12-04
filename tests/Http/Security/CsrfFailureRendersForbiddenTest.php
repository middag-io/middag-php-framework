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

use Middag\Framework\Exception\MiddagCsrfTokenMismatchException;
use Middag\Framework\Http\Contract\AuthenticatorInterface;
use Middag\Framework\Http\Contract\ExceptionRendererInterface;
use Middag\Framework\Http\EventListener\RouteAccessListener;
use Middag\Framework\Http\Security\CsrfTokenVerifierInterface;
use Middag\Framework\Tests\Http\Support\KernelHarness;
use Middag\Framework\Tests\Http\Support\StubAuthenticator;
use Middag\Framework\Tests\Http\Support\StubCsrfVerifier;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * A CSRF refusal is a 403 with the envelope code `csrf_token_mismatch`, never
 * a 419, and it goes through the exception renderer. The targets differ only in
 * the renderer they bind, so the test drives the default renderer and a host
 * renderer.
 *
 * @internal
 */
#[CoversClass(MiddagCsrfTokenMismatchException::class)]
#[CoversClass(RouteAccessListener::class)]
final class CsrfFailureRendersForbiddenTest extends TestCase
{
    #[Test]
    public function aJsonClientGetsTheEnvelopeWithTheCsrfCode(): void
    {
        $response = $this->post(['Accept' => 'application/json']);

        self::assertSame(403, $response->getStatusCode());
        $body = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);
        self::assertFalse($body['success']);
        self::assertSame('csrf_token_mismatch', $body['error']);
        self::assertSame('CSRF token mismatch.', $body['message']);
    }

    #[Test]
    public function aProblemDetailsClientGetsTheCodeToo(): void
    {
        $response = $this->post(['Accept' => 'application/problem+json']);

        self::assertSame(403, $response->getStatusCode());
        $body = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('csrf_token_mismatch', $body['code']);
        self::assertSame(403, $body['status']);
        self::assertSame('urn:middag:error:csrf_token_mismatch', $body['type']);
    }

    #[Test]
    public function anInertiaVisitGetsA403NotA419(): void
    {
        $response = $this->post(['X-Inertia' => 'true', 'Accept' => 'text/html, application/xhtml+xml']);

        self::assertSame(403, $response->getStatusCode());
        self::assertNotSame(419, $response->getStatusCode());
    }

    #[Test]
    public function aBrowserGetsTheHtmlThroughTheRenderer(): void
    {
        $response = $this->post(['Accept' => 'text/html']);

        self::assertSame(403, $response->getStatusCode());
        self::assertStringContainsString('CSRF token mismatch.', (string) $response->getContent());
        self::assertStringStartsWith('text/html', (string) $response->headers->get('Content-Type'));
    }

    #[Test]
    public function aHostRendererReceivesTheCodeAndTheStatus(): void
    {
        $renderer = new class implements ExceptionRendererInterface {
            /** @var list<array{int, string, bool, class-string<Throwable>}> */
            public array $seen = [];

            public function render(Throwable $throwable, Request $request, int $statusCode, string $errorCode, string $message, bool $isJson): Response
            {
                $this->seen[] = [$statusCode, $errorCode, $isJson, $throwable::class];

                return new Response('host page', $statusCode);
            }
        };

        $response = $this->post(['Accept' => 'text/html'], renderer: $renderer);

        self::assertSame('host page', $response->getContent());
        self::assertSame([[403, 'csrf_token_mismatch', false, MiddagCsrfTokenMismatchException::class]], $renderer->seen);
    }

    #[Test]
    public function aValidTokenReachesTheAction(): void
    {
        $response = $this->post(['Accept' => 'application/json'], new StubCsrfVerifier(true));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('done', $response->getContent());
    }

    #[Test]
    public function theExceptionIsA403ThatNamesItsCode(): void
    {
        $exception = new MiddagCsrfTokenMismatchException('x');

        self::assertSame(403, $exception->getStatusCode());
        self::assertSame('csrf_token_mismatch', $exception->getErrorCode());
    }

    /**
     * @param array<string, string> $headers
     */
    private function post(array $headers, ?CsrfTokenVerifierInterface $verifier = null, ?ExceptionRendererInterface $renderer = null): Response
    {
        $harness = KernelHarness::create()
            ->route('write', '/write', static fn (): Response => new Response('done'), ['POST'])
            ->service(AuthenticatorInterface::class, new StubAuthenticator(true))
            ->service(CsrfTokenVerifierInterface::class, $verifier ?? new StubCsrfVerifier(false));

        if ($renderer instanceof ExceptionRendererInterface) {
            $harness->renderer($renderer);
        }

        $request = Request::create('/write', 'POST');

        foreach ($headers as $name => $value) {
            $request->headers->set($name, $value);
        }

        return $harness->build()->handleRequest($request);
    }
}
