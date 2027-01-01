<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Observability;

use Middag\Framework\Observability\Contract\ErrorReporterInterface;
use Middag\Framework\Observability\NullErrorReporter;
use Middag\Framework\Observability\SentryErrorReporter;
use Middag\Framework\Tests\Observability\Support\SentryClient;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Sentry\ClientBuilder;
use Sentry\ClientInterface;
use Sentry\Event;
use Sentry\Transport\Result;
use Sentry\Transport\ResultStatus;
use Sentry\Transport\TransportInterface;

/**
 * @internal
 */
#[CoversClass(NullErrorReporter::class)]
#[CoversClass(SentryErrorReporter::class)]
final class ErrorReporterTest extends TestCase
{
    public function testNullReporterDiscardsWithoutError(): void
    {
        $reporter = new NullErrorReporter();

        self::assertInstanceOf(ErrorReporterInterface::class, $reporter);
        $reporter->report(new RuntimeException('boom'), ['request' => ['path' => '/x']]);

        // Reaching this line proves the no-op default returned without throwing.
        self::assertTrue(true);
    }

    public function testSentryReporterIsANoOpWithoutInitialisedSdk(): void
    {
        $reporter = new SentryErrorReporter();

        self::assertInstanceOf(ErrorReporterInterface::class, $reporter);

        // The SDK was never init()ed in this process: Sentry's capture
        // functions no-op, and the reporter's never-throw contract holds.
        $reporter->report(new RuntimeException('boom'), ['scalar' => 42, 'nested' => ['a' => 1]]);

        self::assertTrue(true);
    }

    public function testSentryReporterRefusesToBeBuiltWithoutTheSdk(): void
    {
        // A process without Composer's autoloader has no Sentry functions,
        // as a site without sentry/sentry installed.
        $src = \dirname(__DIR__, 2) . '/src/Observability';
        $code = \sprintf(
            'require %s; require %s; try { new Middag\Framework\Observability\SentryErrorReporter(); echo "built"; } catch (LogicException $e) { echo $e->getMessage(); }',
            var_export($src . '/Contract/ErrorReporterInterface.php', true),
            var_export($src . '/SentryErrorReporter.php', true),
        );

        $output = shell_exec(escapeshellarg(PHP_BINARY) . ' -n -r ' . escapeshellarg($code) . ' 2>&1');

        self::assertSame('SentryErrorReporter needs sentry/sentry; run "composer require sentry/sentry".', $output);
    }

    public function testSentryReporterForwardsExceptionAndContextToLiveSdk(): void
    {
        $transport = new class implements TransportInterface {
            /** @var list<Event> */
            public array $events = [];

            public function send(Event $event): Result
            {
                $this->events[] = $event;

                return new Result(ResultStatus::success(), $event);
            }

            public function close(?int $timeout = null): Result
            {
                return new Result(ResultStatus::success());
            }
        };

        $client = ClientBuilder::create([
            'dsn' => 'https://public@sentry.invalid/1',
            'default_integrations' => false,
        ])->setTransport($transport)->getClient();

        SentryClient::during($client, static function (): void {
            (new SentryErrorReporter())->report(
                new RuntimeException('live boom'),
                ['request' => ['path' => '/x'], 'scalar' => 42],
            );
        });

        self::assertCount(1, $transport->events);
        $event = $transport->events[0];

        $exceptions = $event->getExceptions();
        self::assertNotEmpty($exceptions);
        self::assertSame('live boom', $exceptions[0]->getValue());

        // Array context passes through; scalars are wrapped per the contract.
        $contexts = $event->getContexts();
        self::assertSame(['path' => '/x'], $contexts['request']);
        self::assertSame(['value' => 42], $contexts['scalar']);
    }

    public function testSentryReporterNeverThrowsWhenTheSdkExplodes(): void
    {
        // The client of the SDK swallows the failures of its transport, so one
        // that throws by itself takes its place.
        $exploding = $this->createMock(ClientInterface::class);
        $exploding->expects(self::once())->method('captureException')
            ->willThrowException(new RuntimeException('sdk exploded'));

        // Telemetry failure must never take the request down.
        SentryClient::during($exploding, static fn () => (new SentryErrorReporter())->report(new RuntimeException('boom')));
    }
}
