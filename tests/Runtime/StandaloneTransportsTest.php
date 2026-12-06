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

use InvalidArgumentException;
use Middag\Framework\Http\Security\AccessDefault;
use Middag\Framework\Runtime\NoAuthenticator;
use Middag\Framework\Runtime\StandaloneApp;
use Middag\Framework\Shared\Util\Environment;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The queue options of the composition fail early, naming the option.
 *
 * @internal
 */
#[CoversClass(StandaloneApp::class)]
final class StandaloneTransportsTest extends TestCase
{
    protected function tearDown(): void
    {
        // create() reports the environment as the host hint; leave none behind.
        Environment::reset();
    }

    /**
     * @param array<string, string> $transports
     */
    #[Test]
    #[DataProvider('refusedOptions')]
    public function aRefusedQueueOptionFailsEarly(string $environment, array $transports, ?string $failure, ?string $database, string $message): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($message);

        StandaloneApp::create(
            projectDir: __DIR__ . '/../Fixtures/App',
            debug: true,
            authenticator: NoAuthenticator::None,
            accessDefault: AccessDefault::Public,
            environment: $environment,
            transports: $transports,
            failureTransport: $failure,
            databaseUrl: $database,
        );
    }

    /**
     * @return iterable<string, array{0: string, 1: array<string, string>, 2: null|string, 3: null|string, 4: string}>
     */
    public static function refusedOptions(): iterable
    {
        yield 'durable without a failure transport' => ['test', ['async' => 'doctrine://default'], null, 'sqlite:///:memory:', '"failureTransport" option is required'];

        yield 'failure transport that is not a transport' => ['test', ['async' => 'in-memory://'], 'failed', null, '"failureTransport" option "failed" is not a key'];

        yield 'in-memory in prod' => ['prod', ['async' => 'in-memory://'], null, null, 'loses every message in prod'];

        yield 'doctrine without a database' => ['test', ['async' => 'doctrine://default', 'failed' => 'doctrine://default?queue_name=failed'], 'failed', null, 'needs the "databaseUrl" option'];
    }
}
