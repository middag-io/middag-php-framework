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

use Middag\Framework\Exception\MiddagInfrastructureException;
use Middag\Framework\Exception\MiddagNotFoundException;
use Middag\Framework\Http\HttpKernel;
use Middag\Framework\Tests\Bus\Command\Fixture\RecordingLogger;
use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Symfony\Bridge\PsrHttpMessage\Factory\HttpFoundationFactory;
use Symfony\Bridge\PsrHttpMessage\Factory\PsrHttpFactory;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;
use Throwable;

/**
 * A MiddagException reaches the client with its message only below 500; a
 * server error is generic on the wire and its message goes to the bound logger.
 * The host's debug flag wins over APP_DEBUG.
 *
 * @internal
 */
#[CoversClass(HttpKernel::class)]
final class KernelMiddagExceptionMessageTest extends TestCase
{
    #[Test]
    public function serverErrorMessageIsGenericAndLoggedThroughTheContainerLogger(): void
    {
        $logger = new RecordingLogger();

        $body = $this->dispatch(new MiddagInfrastructureException('Payment gateway unreachable'), false, $logger);

        self::assertSame('Server Error', $body['message']);
        self::assertArrayNotHasKey('debug', $body);
        self::assertSame(['Unhandled exception rendered as {status}: {message}'], $logger->messagesAtLevel('error'));
        self::assertSame('Payment gateway unreachable', $logger->records[0]['context']['message']);
    }

    #[Test]
    public function clientErrorKeepsTheExceptionMessage(): void
    {
        $body = $this->dispatch(new MiddagNotFoundException('Course 42 not found'), false, null);

        self::assertSame('Course 42 not found', $body['message']);
    }

    #[Test]
    public function hostDebugFalseOverridesAppDebug(): void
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
        self::assertArrayHasKey('debug', $hostUnset);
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

        $psr17 = new Psr17Factory();
        $kernel = new HttpKernel(
            new readonly class($logger) implements ContainerInterface {
                public function __construct(private ?LoggerInterface $logger) {}

                public function get(string $id): mixed
                {
                    if ($id === LoggerInterface::class && $this->logger instanceof LoggerInterface) {
                        return $this->logger;
                    }

                    throw new RuntimeException('Unbound service: ' . $id);
                }

                public function has(string $id): bool
                {
                    return $id === LoggerInterface::class && $this->logger instanceof LoggerInterface;
                }
            },
            $routes,
            new RequestContext(),
            new HttpFoundationFactory(),
            new PsrHttpFactory($psr17, $psr17, $psr17, $psr17),
            $debug,
        );

        $response = $kernel->handle((new ServerRequest('GET', '/boom'))->withHeader('Accept', 'application/json'));

        return json_decode((string) $response->getBody(), true, 512, JSON_THROW_ON_ERROR);
    }
}
