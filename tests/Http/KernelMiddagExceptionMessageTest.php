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

use Middag\Framework\Exception\MiddagAuthorizationException;
use Middag\Framework\Exception\MiddagDomainException;
use Middag\Framework\Exception\MiddagInfrastructureException;
use Middag\Framework\Exception\MiddagNotFoundException;
use Middag\Framework\Http\EventListener\ExceptionRenderListener;
use Middag\Framework\Tests\Bus\Command\Fixture\RecordingLogger;
use Middag\Framework\Tests\Http\Support\ContainerKernel;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;
use Throwable;

/**
 * A MiddagException reaches the client with its message only below 500; a
 * server error is generic on the wire and its message goes to the bound logger.
 * The debug detail appears only for a 5xx and only when the host passes
 * debug true; APP_DEBUG and MIDDAG_DEBUG never turn it on.
 *
 * @internal
 */
#[CoversClass(ExceptionRenderListener::class)]
final class KernelMiddagExceptionMessageTest extends TestCase
{
    #[Test]
    public function serverErrorMessageIsGenericAndLoggedOnceThroughTheContainerLogger(): void
    {
        $logger = new RecordingLogger();

        $exception = new MiddagInfrastructureException('Payment gateway unreachable');
        $body = $this->dispatch($exception, false, $logger);

        self::assertSame('Server Error', $body['message']);
        self::assertArrayNotHasKey('debug', $body);
        // One log line per failure, written by Symfony's ErrorListener (the
        // renderer never logs). FW-010 gives a MiddagException the level
        // `error`; until the exception family declares it, Symfony's default
        // for a 500 applies (`critical`), so both are accepted here.
        self::assertCount(1, $logger->records);
        self::assertContains($logger->records[0]['level'], ['error', 'critical']);
        self::assertStringStartsWith('Uncaught PHP Exception', $logger->records[0]['message']);
        self::assertStringContainsString('Payment gateway unreachable', $logger->records[0]['message']);
        self::assertSame($exception, $logger->records[0]['context']['exception']);
    }

    #[Test]
    #[DataProvider('errorCodes')]
    public function aMiddagExceptionGetsTheErrorCodeOfItsStatusLikeAnHttpException(Throwable $exception, string $errorCode): void
    {
        $body = $this->dispatch($exception, false, null);

        self::assertSame($errorCode, $body['error']);
        self::assertSame(['success', 'error', 'message'], array_keys($body));
    }

    /**
     * @return iterable<string, array{Throwable, string}>
     */
    public static function errorCodes(): iterable
    {
        yield 'MiddagNotFoundException' => [new MiddagNotFoundException('Course 42 not found'), 'not_found'];

        yield 'NotFoundHttpException' => [new NotFoundHttpException('Course 42 not found'), 'not_found'];

        yield 'MiddagAuthorizationException' => [new MiddagAuthorizationException('No access'), 'forbidden'];

        yield 'AccessDeniedHttpException' => [new AccessDeniedHttpException('No access'), 'forbidden'];

        yield 'MiddagDomainException' => [new MiddagDomainException('Bad state'), 'http_error'];

        yield 'MiddagInfrastructureException' => [new MiddagInfrastructureException('Gateway down'), 'server_error'];
    }

    #[Test]
    public function clientErrorKeepsTheExceptionMessage(): void
    {
        $body = $this->dispatch(new MiddagNotFoundException('Course 42 not found'), false, null);

        self::assertSame('Course 42 not found', $body['message']);
    }

    #[Test]
    public function clientErrorNeverCarriesDebugEvenWithHostDebugTrue(): void
    {
        $body = $this->dispatch(new MiddagNotFoundException('Course 42 not found'), true, null);

        self::assertSame('Course 42 not found', $body['message']);
        self::assertArrayNotHasKey('debug', $body);
    }

    #[Test]
    public function serverErrorCarriesDebugOnlyWithHostDebugTrue(): void
    {
        $on = $this->dispatch(new RuntimeException('secret detail'), true, null);
        $off = $this->dispatch(new RuntimeException('secret detail'), false, null);
        $unset = $this->dispatch(new RuntimeException('secret detail'), null, null);

        self::assertIsArray($on['debug'] ?? null);
        self::assertSame('secret detail', $on['debug']['message'] ?? null);
        self::assertArrayNotHasKey('debug', $off);
        self::assertSame('Server Error', $off['message']);
        self::assertArrayNotHasKey('debug', $unset);
        self::assertSame('Server Error', $unset['message']);
    }

    #[Test]
    public function appDebugEnvironmentNeverTurnsDebugOn(): void
    {
        $previous = $_ENV['APP_DEBUG'] ?? null;
        $_ENV['APP_DEBUG'] = '1';

        try {
            $hostOff = $this->dispatch(new RuntimeException('secret detail'), false, null);
            $hostUnset = $this->dispatch(new RuntimeException('secret detail'), null, null);
        } finally {
            if ($previous === null) {
                unset($_ENV['APP_DEBUG']);
            } else {
                $_ENV['APP_DEBUG'] = $previous;
            }
        }

        self::assertArrayNotHasKey('debug', $hostOff);
        self::assertArrayNotHasKey('debug', $hostUnset);
        self::assertSame('Server Error', $hostUnset['message']);
    }

    #[Test]
    #[RunInSeparateProcess]
    public function middagDebugConstantNeverTurnsDebugOn(): void
    {
        unset($_ENV['APP_DEBUG']);
        define('MIDDAG_DEBUG', true);

        $hostUnset = $this->dispatch(new RuntimeException('secret detail'), null, null);
        $clientError = $this->dispatch(new MiddagNotFoundException('Course 42 not found'), null, null);

        self::assertArrayNotHasKey('debug', $hostUnset);
        self::assertSame('Server Error', $hostUnset['message']);
        self::assertArrayNotHasKey('debug', $clientError);
    }

    /**
     * @return array<string, mixed>
     */
    private function dispatch(Throwable $exception, ?bool $debug, ?LoggerInterface $logger): array
    {
        $routes = new RouteCollection();
        $routes->add('boom', new Route('/boom', ['_controller' => static function () use ($exception): never {
            throw $exception;
        }]));

        $instances = $logger instanceof LoggerInterface ? [LoggerInterface::class => $logger] : [];
        $kernel = ContainerKernel::build($routes, debug: $debug, instances: $instances);

        $response = $kernel->handle((new ServerRequest('GET', '/boom'))->withHeader('Accept', 'application/json'));

        return json_decode((string) $response->getBody(), true, 512, JSON_THROW_ON_ERROR);
    }
}
