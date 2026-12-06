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

use FilesystemIterator;
use Middag\Framework\Http\Security\AccessDefault;
use Middag\Framework\Kernel\Facade\AbstractFacade;
use Middag\Framework\Persistence\Model;
use Middag\Framework\Runtime\Internal\RateLimiterPruneCommand;
use Middag\Framework\Runtime\NoAuthenticator;
use Middag\Framework\Runtime\StandaloneApp;
use Middag\Framework\Shared\Util\Environment;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Symfony\Component\Cache\Adapter\FilesystemAdapter;
use Symfony\Component\Console\Command\LazyCommand;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Filesystem\Filesystem;

/**
 * `middag:rate-limiter:prune` deletes the expired entries of the pool.
 *
 * @internal
 */
#[CoversClass(RateLimiterPruneCommand::class)]
final class RateLimiterPruneCommandTest extends TestCase
{
    private const string POOL = __DIR__ . '/../Fixtures/App/var/prune-test';

    protected function tearDown(): void
    {
        (new Filesystem())->remove(self::POOL);
        Environment::reset();
        AbstractFacade::clearResolvedInstances();
        AbstractFacade::setFacadeContainer(null);
        Model::unsetEventDispatcher();
    }

    #[Test]
    public function theCompositionConsoleHasTheCommand(): void
    {
        $console = StandaloneApp::create(projectDir: __DIR__ . '/../Fixtures/App', debug: true, authenticator: NoAuthenticator::None, accessDefault: AccessDefault::Public, environment: 'test')->console();

        $command = $console->find('middag:rate-limiter:prune');

        self::assertInstanceOf(RateLimiterPruneCommand::class, $command instanceof LazyCommand ? $command->getCommand() : $command);
    }

    #[Test]
    public function itDeletesTheExpiredEntriesAndKeepsTheLiveOnes(): void
    {
        $pool = new FilesystemAdapter('limiter', 0, self::POOL);
        $pool->save($pool->getItem('expired')->set(1)->expiresAfter(1));
        $pool->save($pool->getItem('live')->set(2)->expiresAfter(3600));
        self::assertSame(2, $this->files());

        usleep(1_100_000);
        $tester = new CommandTester(new RateLimiterPruneCommand($pool));

        self::assertSame(0, $tester->execute([]));
        self::assertSame(1, $this->files());
        self::assertTrue((new FilesystemAdapter('limiter', 0, self::POOL))->getItem('live')->isHit());
    }

    private function files(): int
    {
        $count = 0;

        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(self::POOL, FilesystemIterator::SKIP_DOTS)) as $file) {
            $count += $file->isFile() ? 1 : 0;
        }

        return $count;
    }
}
