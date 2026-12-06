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
use Middag\Framework\Tests\Fixtures\OverridingApp\src\ProjectUrlGenerator;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\NullAdapter;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpClient\TraceableHttpClient;
use Symfony\Component\HttpFoundation\Request;

/**
 * The project's config/services.php wins over each replaceable default of the
 * composition: `cache.app`, the HTTP client, the DBAL connection, the
 * connection adapter and the URL generator (the mailer transport and the
 * logger are covered by {@see StandaloneProjectConfigTest}).
 *
 * @internal
 */
#[CoversClass(StandaloneApp::class)]
#[CoversClass(StandaloneBootstrap::class)]
final class StandaloneProjectDefaultsTest extends TestCase
{
    private const string APP = __DIR__ . '/../Fixtures/OverridingApp';

    protected function setUp(): void
    {
        (new Filesystem())->remove(self::APP . '/var');
        $this->releaseSlots();
    }

    protected function tearDown(): void
    {
        Environment::reset();
        $this->releaseSlots();
        (new Filesystem())->remove(self::APP . '/var');
    }

    #[Test]
    public function theProjectDefinitionsWin(): void
    {
        $app = StandaloneApp::create(
            projectDir: self::APP,
            debug: true,
            authenticator: NoAuthenticator::None,
            accessDefault: AccessDefault::Public,
            environment: 'test',
            databaseUrl: 'sqlite:///:memory:',
        );

        $response = $app->handle(Request::create('/probe'));
        self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());

        $probe = json_decode((string) $response->getContent(), true, flags: \JSON_THROW_ON_ERROR);

        self::assertSame([
            'cache' => NullAdapter::class,
            'client' => TraceableHttpClient::class,
            'connection' => 'project',
            'adapter' => true,
            'urls' => ProjectUrlGenerator::class,
        ], $probe);
    }

    private function releaseSlots(): void
    {
        AbstractFacade::clearResolvedInstances();
        AbstractFacade::setFacadeContainer(null);
        Model::unsetEventDispatcher();
    }
}
