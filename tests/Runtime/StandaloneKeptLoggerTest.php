<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Runtime;

use Middag\Framework\Http\Security\AccessDefault;
use Middag\Framework\Kernel\Container\LateService;
use Middag\Framework\Kernel\Facade\AbstractFacade;
use Middag\Framework\Persistence\Model;
use Middag\Framework\Runtime\NoAuthenticator;
use Middag\Framework\Runtime\StandaloneApp;
use Middag\Framework\Shared\Util\Environment;
use Monolog\Handler\TestHandler;
use Monolog\Logger;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\Request;
use WeakReference;

/**
 * @internal
 */
#[CoversClass(LateService::class)]
final class StandaloneKeptLoggerTest extends TestCase
{
    protected function tearDown(): void
    {
        $this->discard();
    }

    #[Test]
    public function whoKeepsTheLoggerDoesNotKeepTheContainer(): void
    {
        (new Filesystem())->remove(__DIR__ . '/../Fixtures/App/var/cache/test/container');
        $lines = new TestHandler();
        $kept = [];
        $containers = [];

        // The first one compiles, and the second starts from the container on disk.
        foreach ([1, 2] as $turn) {
            $app = StandaloneApp::create(
                projectDir: __DIR__ . '/../Fixtures/App',
                authenticator: NoAuthenticator::None,
                debug: false,
                accessDefault: AccessDefault::Public,
                environment: 'test',
                trustedHosts: ['^localhost$'],
                logger: new Logger('app', [$lines]),
            );
            $logger = $app->container()->get(LoggerInterface::class);
            self::assertInstanceOf(LoggerInterface::class, $logger);
            $logger->error('before_the_end');
            $kept[] = $logger;
            $containers[] = WeakReference::create($app->container());
            unset($app, $logger);
            $this->discard();
        }

        gc_collect_cycles();
        self::assertNull($containers[0]->get());
        self::assertNull($containers[1]->get());

        $kept[1]->error('after_the_end');
        self::assertSame(['before_the_end', 'before_the_end', 'after_the_end'], array_column($lines->getRecords(), 'message'));
    }

    private function discard(): void
    {
        Request::setTrustedProxies([], -1);
        Request::setTrustedHosts([]);
        Environment::reset();
        AbstractFacade::clearResolvedInstances();
        AbstractFacade::setFacadeContainer(null);
        Model::unsetEventDispatcher();
    }
}
