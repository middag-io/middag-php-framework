<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Bus\Worker;

use Middag\Framework\Bus\Worker\WorkerFactory;
use Middag\Framework\Bus\Worker\WorkerRunOptions;
use Middag\Framework\Runtime\StandaloneRuntime;
use Middag\Framework\Tests\Bus\Worker\Fixture\WorkerJob;
use Middag\Framework\Tests\Bus\Worker\Fixture\WorkerJobHandler;
use PDO;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Messenger\Retry\MultiplierRetryStrategy;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;

/**
 * The standalone runtime exposes the worker entry point: its bus sends through
 * the dispatcher the worker listens on, with Symfony's retry and failure
 * listeners (FW-008, The worker).
 *
 * @internal
 */
#[CoversClass(StandaloneRuntime::class)]
final class StandaloneRuntimeWorkerTest extends TestCase
{
    protected function setUp(): void
    {
        WorkerJobHandler::$attempts = [];
    }

    #[Test]
    public function itExposesOneWorkerFactoryOverItsTransports(): void
    {
        $runtime = $this->runtime($async = new InMemoryTransport(), new InMemoryTransport());

        self::assertInstanceOf(WorkerFactory::class, $runtime->worker());
        self::assertSame($runtime->worker(), $runtime->worker());
        self::assertSame(['async' => $async], $runtime->worker()->receivers('async'));
    }

    #[Test]
    public function aQueuedMessageIsDrainedByTheWorker(): void
    {
        $runtime = $this->runtime(new InMemoryTransport(), new InMemoryTransport());
        $runtime->bus()->dispatch(new WorkerJob('a'));
        self::assertSame([], WorkerJobHandler::$attempts, 'routed to the transport, not handled inline');

        $runtime->worker()->run($runtime->worker()->receivers('async'), new WorkerRunOptions(stopWhenIdle: true, sleepMicroseconds: 0));

        self::assertSame(['a'], WorkerJobHandler::$attempts);
    }

    #[Test]
    public function aFailingMessageIsRetriedThenSentToTheFailureTransport(): void
    {
        $runtime = $this->runtime($async = new InMemoryTransport(), $failed = new InMemoryTransport());
        $runtime->bus()->dispatch(new WorkerJob('fail'));

        $runtime->worker()->run(['async' => $async], new WorkerRunOptions(stopWhenIdle: true, sleepMicroseconds: 0));

        self::assertSame(['fail', 'fail', 'fail'], WorkerJobHandler::$attempts, 'one attempt and two retries');
        self::assertCount(1, $failed->getSent());
    }

    private function runtime(InMemoryTransport $async, InMemoryTransport $failed): StandaloneRuntime
    {
        return new StandaloneRuntime(
            pdo: new PDO('sqlite::memory:'),
            transports: ['async' => $async, 'failed' => $failed],
            handlers: [WorkerJob::class => [new WorkerJobHandler()]],
            failureTransport: 'failed',
            retryStrategies: ['async' => new MultiplierRetryStrategy(2, 0)],
        );
    }
}
