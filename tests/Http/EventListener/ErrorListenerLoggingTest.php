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

use Exception;
use Middag\Framework\Exception\MiddagNotFoundException;
use Middag\Framework\Http\HttpKernelFactory;
use Middag\Framework\Tests\Http\Support\KernelHarness;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use RuntimeException;
use Stringable;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\WithHttpStatus;
use Symfony\Component\HttpKernel\Attribute\WithLogLevel;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Throwable;

/**
 * The log line of a failure, written by Symfony's `ErrorListener` as the
 * framework wires it (FW-010): one line per failure, its level from the
 * `middag.exceptions_mapping` entry first, then `#[WithLogLevel]`, then
 * Symfony's default, and a logger that throws never changes the response.
 *
 * @internal
 */
#[CoversClass(HttpKernelFactory::class)]
final class ErrorListenerLoggingTest extends TestCase
{
    #[Test]
    public function aFailureWritesOneLogLine(): void
    {
        $logger = new LevelCollector();

        $response = $this->failWith(new MiddagNotFoundException('no such order'), $logger);

        self::assertSame(404, $response->getStatusCode());
        self::assertCount(1, $logger->records);
    }

    #[Test]
    public function theMappingLevelDecidesBeforeTheAttribute(): void
    {
        $logger = new LevelCollector();

        $this->failWith(new LoggingAttributedFailure('x'), $logger, [
            LoggingAttributedFailure::class => ['log_level' => 'alert', 'status_code' => null, 'log_channel' => null],
        ]);

        self::assertSame(['alert'], $logger->levels());
    }

    #[Test]
    public function theAttributeLevelDecidesBeforeTheDefault(): void
    {
        $logger = new LevelCollector();

        $response = $this->failWith(new LoggingAttributedFailure('x'), $logger);

        self::assertSame(418, $response->getStatusCode());
        self::assertSame(['warning'], $logger->levels());
    }

    #[Test]
    public function withNeitherTheDefaultIsCriticalForA500(): void
    {
        $logger = new LevelCollector();

        $response = $this->failWith(new RuntimeException('boom'), $logger);

        self::assertSame(500, $response->getStatusCode());
        self::assertSame(['critical'], $logger->levels());
    }

    #[Test]
    public function aFrameworkDefaultKeepsASymfonyNotFoundAtInfo(): void
    {
        $logger = new LevelCollector();

        $this->failWith(new NotFoundHttpException('gone'), $logger);

        self::assertSame(['info'], $logger->levels());
    }

    #[Test]
    public function aFailingLoggerDoesNotChangeTheResponse(): void
    {
        $withoutLogger = $this->failWith(new MiddagNotFoundException('no such order'), null);
        $withFailingLogger = $this->failWith(new MiddagNotFoundException('no such order'), new class extends AbstractLogger {
            public function log(mixed $level, string|Stringable $message, array $context = []): void
            {
                throw new RuntimeException('the log backend is down');
            }
        });

        self::assertSame(404, $withFailingLogger->getStatusCode());
        self::assertSame($withoutLogger->getStatusCode(), $withFailingLogger->getStatusCode());
        self::assertSame($withoutLogger->getContent(), $withFailingLogger->getContent());
    }

    /**
     * @param array<class-string, array{log_level: null|string, status_code: null|int, log_channel: null|string}> $mapping
     */
    private function failWith(Throwable $failure, ?AbstractLogger $logger, array $mapping = []): Response
    {
        $harness = KernelHarness::create()
            ->route('fail', '/fail', static function () use ($failure): never {
                throw $failure;
            })
            ->configure(static function (ContainerBuilder $container) use ($mapping): void {
                if ([] !== $mapping) {
                    $container->setParameter('middag.exceptions_mapping', $mapping);
                }
            });

        if ($logger instanceof AbstractLogger) {
            $harness->logger($logger);
        }

        return $harness->build()->handleRequest(Request::create('/fail', 'GET', server: ['HTTP_ACCEPT' => 'application/json']));
    }
}

/**
 * @internal
 */
final class LevelCollector extends AbstractLogger
{
    /** @var list<array{level: mixed, message: string}> */
    public array $records = [];

    public function log(mixed $level, string|Stringable $message, array $context = []): void
    {
        $this->records[] = ['level' => $level, 'message' => (string) $message];
    }

    /**
     * @return list<mixed>
     */
    public function levels(): array
    {
        return array_column($this->records, 'level');
    }
}

/**
 * @internal
 */
#[WithHttpStatus(418)]
#[WithLogLevel('warning')]
final class LoggingAttributedFailure extends Exception {}
