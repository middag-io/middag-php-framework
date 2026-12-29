<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Integration;

use Closure;
use LogicException;
use Middag\Framework\Http\Auth\SessionAuthenticator;
use Middag\Framework\Http\Auth\SessionCapabilityChecker;
use Middag\Framework\Http\Contract\CapabilityCheckerInterface;
use Middag\Framework\Http\Contract\CapabilitySourceInterface;
use Middag\Framework\Http\Security\AccessDefault;
use Middag\Framework\Kernel\Facade\AbstractFacade;
use Middag\Framework\Kernel\Module\AbstractModule;
use Middag\Framework\Persistence\Model;
use Middag\Framework\Runtime\StandaloneApp;
use Middag\Framework\Shared\Util\Environment;
use Middag\Framework\Tests\Fixtures\CapabilityApp\Module\Checker\CheckerModule;
use Middag\Framework\Tests\Fixtures\CapabilityApp\Module\Source\MemorySource;
use Middag\Framework\Tests\Fixtures\CapabilityApp\Module\Source\SourceModule;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Stringable;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\Request;

/**
 * An application with no host says who has a capability through its own source,
 * read on each request; with a route that needs one and no source, it does not
 * start.
 *
 * @internal
 */
#[CoversClass(StandaloneApp::class)]
#[CoversClass(SessionCapabilityChecker::class)]
final class StandaloneCapabilitySourceTest extends TestCase
{
    private const string APP = __DIR__ . '/../Fixtures/CapabilityApp';

    /** @var array<string, string> */
    private array $jar = [];

    /** @var list<string> */
    private array $errors = [];

    protected function setUp(): void
    {
        MemorySource::$capabilities = [7 => ['reports.view']];
        MemorySource::$reads = 0;
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove(self::APP . '/var');
        AbstractFacade::clearResolvedInstances();
        AbstractFacade::setFacadeContainer(null);
        Model::unsetEventDispatcher();
        Environment::reset();
        Request::setTrustedHosts([]);
    }

    #[Test]
    public function aCapabilityThatWasTakenAwayStopsAtTheNextRequest(): void
    {
        $app = $this->app([SourceModule::class]);
        $this->send($app, 'POST', '/login');

        self::assertSame(200, $this->send($app, 'GET', '/reports'));

        MemorySource::$capabilities = [7 => []];
        self::assertSame(403, $this->send($app, 'GET', '/reports'));
        self::assertSame(2, MemorySource::$reads, 'one read for each request');

        MemorySource::$capabilities = [7 => ['reports.view']];
        self::assertSame(200, $this->send($app, 'GET', '/reports'));
    }

    #[Test]
    public function aSourceThatFailsRefusesAndTheErrorIsLogged(): void
    {
        $app = $this->app([SourceModule::class]);
        $this->send($app, 'POST', '/login');
        self::assertSame(200, $this->send($app, 'GET', '/reports'));

        MemorySource::$capabilities = null;

        self::assertSame(403, $this->send($app, 'GET', '/reports'));
        self::assertStringContainsString('The capability checker failed', implode("\n", $this->errors));
    }

    #[Test]
    #[DataProvider('environments')]
    public function aRouteThatNeedsACapabilityWithNoSourceStopsTheStart(string $environment): void
    {
        try {
            $this->app([], $environment);
            self::fail('The start must stop: a route requires a capability and nothing says who has it.');
        } catch (LogicException $logicException) {
            self::assertStringContainsString('route "reports"', $logicException->getMessage());
            self::assertStringContainsString(CapabilitySourceInterface::class, $logicException->getMessage());
            self::assertStringContainsString(CapabilityCheckerInterface::class, $logicException->getMessage());
        }
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function environments(): iterable
    {
        yield 'test' => ['test'];

        yield 'production' => ['prod'];
    }

    #[Test]
    public function anApplicationWithItsOwnCheckerNeedsNoSource(): void
    {
        $app = $this->app([CheckerModule::class]);
        $this->send($app, 'POST', '/login');

        self::assertSame(200, $this->send($app, 'GET', '/reports'));
    }

    /**
     * @param list<class-string<AbstractModule>> $modules
     */
    private function app(array $modules, string $environment = 'test'): StandaloneApp
    {
        $logger = new class(function (string $message): void {
            $this->errors[] = $message;
        }) extends AbstractLogger {
            public function __construct(private readonly Closure $keep) {}

            public function log(mixed $level, string|Stringable $message, array $context = []): void
            {
                if ('error' === $level) {
                    ($this->keep)((string) $message);
                }
            }
        };

        return StandaloneApp::create(
            projectDir: self::APP,
            authenticator: SessionAuthenticator::class,
            debug: 'prod' !== $environment,
            accessDefault: AccessDefault::RequireLogin,
            environment: $environment,
            trustedHosts: ['^localhost$'],
            logger: $logger,
            modules: $modules,
        );
    }

    private function send(StandaloneApp $app, string $method, string $path): int
    {
        $request = Request::create($path, $method, cookies: $this->jar, server: ['HTTP_ACCEPT' => 'application/json']);
        $response = $app->handle($request);
        $app->terminate($request, $response);

        foreach ($response->headers->getCookies() as $cookie) {
            $this->jar[$cookie->getName()] = (string) $cookie->getValue();
        }

        return $response->getStatusCode();
    }
}
