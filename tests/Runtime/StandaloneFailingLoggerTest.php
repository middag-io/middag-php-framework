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
use Middag\Framework\Runtime\Internal\StandaloneBootstrap;
use Middag\Framework\Runtime\NoAuthenticator;
use Middag\Framework\Runtime\StandaloneApp;
use Middag\Framework\Shared\Util\Environment;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use RuntimeException;
use Stringable;
use Symfony\Component\HttpFoundation\Request;

/**
 * The place of the log is broken, and the application goes on (LOG-07).
 *
 * @internal
 */
#[CoversClass(StandaloneApp::class)]
#[CoversClass(StandaloneBootstrap::class)]
final class StandaloneFailingLoggerTest extends TestCase
{
    private string $errorLog;

    private string $previousErrorLog;

    protected function setUp(): void
    {
        $this->errorLog = (string) tempnam(sys_get_temp_dir(), 'mfw-failing-log');
        $this->previousErrorLog = (string) ini_set('error_log', $this->errorLog);
    }

    protected function tearDown(): void
    {
        ini_set('error_log', $this->previousErrorLog);
        unlink($this->errorLog);
        Request::setTrustedProxies([], -1);
        Request::setTrustedHosts([]);
        Environment::reset();
        AbstractFacade::clearResolvedInstances();
        AbstractFacade::setFacadeContainer(null);
        Model::unsetEventDispatcher();
    }

    #[Test]
    public function aControllerThatWritesToABrokenLogStillAnswers(): void
    {
        $logger = new class extends AbstractLogger {
            public int $calls = 0;

            public function log(mixed $level, string|Stringable $message, array $context = []): void
            {
                ++$this->calls;

                throw new RuntimeException('disk full');
            }
        };

        $response = StandaloneApp::create(
            projectDir: __DIR__ . '/../Fixtures/App',
            debug: true,
            authenticator: NoAuthenticator::None,
            accessDefault: AccessDefault::Public,
            environment: 'test',
            logger: $logger,
        )->handle(Request::create('http://localhost/log'));

        self::assertSame(200, $response->getStatusCode());
        self::assertGreaterThan(0, $logger->calls);
        self::assertStringContainsString('was not written: RuntimeException.', (string) file_get_contents($this->errorLog));
        self::assertStringNotContainsString('hunter2', (string) file_get_contents($this->errorLog));
    }
}
