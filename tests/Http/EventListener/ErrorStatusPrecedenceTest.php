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

use Middag\Framework\Exception\MiddagException;
use Middag\Framework\Http\EventListener\ExceptionRenderListener;
use Middag\Framework\Tests\Http\EventListener\Support\KernelBuilder;
use Monolog\Handler\TestHandler;
use Monolog\Level;
use Monolog\Logger;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\HttpFoundation\Exception\SuspiciousOperationException;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\WithHttpStatus;
use Symfony\Component\HttpKernel\Attribute\WithLogLevel;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Throwable;

/**
 * Status and log precedence of the error pipeline, with Symfony's
 * `ErrorListener` in status and log mode (no controller) and the framework
 * render listener: the exception's own status, `#[WithHttpStatus]` on a foreign
 * exception, `#[WithLogLevel]`, the code of the original class when an exception
 * mapping wrapped it, a request exception as 400, and one log line per 5xx.
 *
 * @internal
 */
#[CoversClass(ExceptionRenderListener::class)]
final class ErrorStatusPrecedenceTest extends TestCase
{
    #[Test]
    public function middagExceptionStatusIsTheResponseStatus(): void
    {
        $response = $this->failWith(new class('conflict') extends MiddagException {
            public function getStatusCode(): int
            {
                return 409;
            }
        });

        self::assertSame(409, $response->getStatusCode());
        self::assertSame('http_error', $this->body($response)['error']);
        self::assertSame('conflict', $this->body($response)['message']);
    }

    #[Test]
    public function middagExceptionHeadersReachTheResponse(): void
    {
        $response = $this->failWith(new class('nope') extends MiddagException {
            public function getStatusCode(): int
            {
                return 405;
            }

            public function getHeaders(): array
            {
                return ['Allow' => 'GET'];
            }
        });

        self::assertSame(405, $response->getStatusCode());
        self::assertSame('GET', $response->headers->get('Allow'));
    }

    #[Test]
    public function withHttpStatusOnAForeignExceptionIsRead(): void
    {
        $response = $this->failWith(new #[WithHttpStatus(418)] class('teapot') extends RuntimeException {});

        self::assertSame(418, $response->getStatusCode());
    }

    #[Test]
    public function withLogLevelChangesTheLevelOfTheOneLogLine(): void
    {
        $handler = new TestHandler();
        $response = $this->failWith(
            new #[WithLogLevel('warning')]
            #[WithHttpStatus(400)]
            class('careful') extends RuntimeException {},
            new Logger('test', [$handler]),
        );

        self::assertSame(400, $response->getStatusCode());
        self::assertCount(1, $handler->getRecords());
        self::assertTrue($handler->hasRecordThatPasses(static fn ($r): bool => Level::Warning === $r->level, Level::Warning));
    }

    #[Test]
    public function aForeignExceptionWithoutStatusIsA500WithNoHeaders(): void
    {
        $response = $this->failWith(new RuntimeException('boom'));

        self::assertSame(500, $response->getStatusCode());
        self::assertSame('server_error', $this->body($response)['error']);
        self::assertSame('Server Error', $this->body($response)['message']);
        self::assertFalse($response->headers->has('Allow'));
    }

    #[Test]
    public function aMappingOfTheHostDecidesTheStatusAndTheOriginalClassKeepsItsErrorCode(): void
    {
        $original = new class('wrapped') extends RuntimeException {
            public function getErrorCode(): string
            {
                return 'quota_exceeded';
            }
        };

        $response = $this->failWith($original, null, [
            $original::class => ['log_level' => null, 'status_code' => 429, 'log_channel' => null],
        ]);

        self::assertSame(429, $response->getStatusCode());
        self::assertSame('quota_exceeded', $this->body($response)['error']);
    }

    #[Test]
    public function aWrappedExceptionShowsTheStatusTextNotItsMessage(): void
    {
        $original = new class('secret driver detail') extends RuntimeException {};

        $response = $this->failWith($original, null, [
            $original::class => ['log_level' => null, 'status_code' => 400, 'log_channel' => null],
        ]);

        self::assertSame(400, $response->getStatusCode());
        self::assertSame('Bad Request', $this->body($response)['message']);
    }

    #[Test]
    public function aRequestExceptionIsA400(): void
    {
        $response = $this->failWith(new SuspiciousOperationException('Invalid Host'));

        self::assertSame(400, $response->getStatusCode());
        self::assertSame('Bad Request', $this->body($response)['message']);
    }

    #[Test]
    public function aServerErrorIsLoggedOnce(): void
    {
        $handler = new TestHandler();
        $response = $this->failWith(new RuntimeException('boom'), new Logger('test', [$handler]));

        self::assertSame(500, $response->getStatusCode());
        self::assertCount(1, $handler->getRecords());
        self::assertSame(Level::Critical, $handler->getRecords()[0]->level);
    }

    /**
     * @param array<class-string, array{log_level: null|string, status_code: null|int, log_channel: null|string}> $mapping
     */
    private function failWith(Throwable $failure, ?Logger $logger = null, array $mapping = []): Response
    {
        $builder = (new KernelBuilder())
            ->route('fail', '/fail', static function () use ($failure): never {
                throw $failure;
            })
            ->withErrorPipeline($logger, false, $mapping);

        $request = Request::create('/fail', 'GET', server: ['HTTP_ACCEPT' => 'application/json', 'HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest']);

        return $builder->build()->handle($request, HttpKernelInterface::MAIN_REQUEST, true);
    }

    /**
     * @return array<string, mixed>
     */
    private function body(Response $response): array
    {
        $decoded = json_decode((string) $response->getContent(), true);
        self::assertIsArray($decoded);

        return $decoded;
    }
}
