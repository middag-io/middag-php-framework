<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Runtime;

use Middag\Framework\Http\Security\AccessDefault;
use Middag\Framework\Kernel\Facade\AbstractFacade;
use Middag\Framework\Persistence\Model;
use Middag\Framework\Runtime\NoAuthenticator;
use Middag\Framework\Runtime\StandaloneApp;
use Middag\Framework\Shared\Util\Environment;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Stringable;
use Symfony\Component\HttpFoundation\Request;

/**
 * A logger injected into the composition never receives a secret: the
 * composition wraps it in the redacting logger, on the path of a service that
 * logs and on the error path of the kernel.
 *
 * @internal
 */
#[CoversClass(StandaloneApp::class)]
final class ComposedLoggerRedactionTest extends TestCase
{
    /** @var list<array{level: mixed, message: string, context: array<mixed>}> */
    private array $records = [];

    protected function tearDown(): void
    {
        Request::setTrustedProxies([], -1);
        Request::setTrustedHosts([]);
        Environment::reset();
        AbstractFacade::clearResolvedInstances();
        AbstractFacade::setFacadeContainer(null);
        Model::unsetEventDispatcher();
    }

    #[Test]
    public function aServiceLogRecordReachesTheInjectedLoggerRedacted(): void
    {
        $response = $this->app()->handle(Request::create('http://localhost/log'));

        self::assertSame(200, $response->getStatusCode());
        $record = $this->recordWith('login failed');
        self::assertNotSame('hunter2', $record['context']['password']);
        self::assertNotSame('abc123', $record['context']['token']);
        self::assertSame('ana', $record['context']['user'], 'a field that is not a secret is kept');
        self::assertStringNotContainsString('abc123', $record['message']);
    }

    #[Test]
    public function theKernelErrorPathReachesTheInjectedLoggerRedacted(): void
    {
        $response = $this->app()->handle(Request::create('http://localhost/boom'));

        self::assertSame(500, $response->getStatusCode());
        self::assertNotSame([], $this->records);

        foreach ($this->records as $record) {
            self::assertStringNotContainsString('hunter2', $record['message'] . json_encode($record['context'], \JSON_PARTIAL_OUTPUT_ON_ERROR));
        }
    }

    /**
     * @return array{level: mixed, message: string, context: array<mixed>}
     */
    private function recordWith(string $fragment): array
    {
        foreach ($this->records as $record) {
            if (str_contains($record['message'], $fragment)) {
                return $record;
            }
        }

        self::fail(sprintf('No record holds "%s".', $fragment));
    }

    private function app(): StandaloneApp
    {
        $records = &$this->records;
        $logger = new class($records) extends AbstractLogger {
            /** @param list<array{level: mixed, message: string, context: array<mixed>}> $records */
            public function __construct(private array &$records) {}

            public function log(mixed $level, string|Stringable $message, array $context = []): void
            {
                $this->records[] = ['level' => $level, 'message' => (string) $message, 'context' => $context];
            }
        };

        return StandaloneApp::create(
            projectDir: __DIR__ . '/../Fixtures/App',
            debug: true,
            authenticator: NoAuthenticator::None,
            accessDefault: AccessDefault::Public,
            environment: 'test',
            logger: $logger,
        );
    }
}
