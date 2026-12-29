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

use Doctrine\DBAL\DriverManager;
use InvalidArgumentException;
use Middag\Framework\Database\Schema\DbalSchemaBuilderAdapter;
use Middag\Framework\Database\Schema\SchemaAttributeReader;
use Middag\Framework\Http\Auth\SessionAuthenticator;
use Middag\Framework\Http\Contract\AuthenticatorInterface;
use Middag\Framework\Http\Security\AccessDefault;
use Middag\Framework\Http\Session\DatabaseSessionGenerationStore;
use Middag\Framework\Kernel\Facade\AbstractFacade;
use Middag\Framework\Persistence\Model;
use Middag\Framework\Runtime\StandaloneApp;
use Middag\Framework\Shared\Util\Environment;
use Middag\Framework\Tests\Fixtures\EndSessionsApp\src\WrappingAuthenticator;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Clock\Clock;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Clock\NativeClock;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\Request;

/**
 * An application with no host ends a session: at a fixed time after the login,
 * and every session of a person when it is asked. For the second, the store is
 * bound in `config/services.php` and reaches `SessionAuthenticator::class` by
 * autowiring. Each browser is an application of its own, because the session
 * of the test environment is one per application, over one database.
 *
 * @internal
 */
#[CoversClass(StandaloneApp::class)]
#[CoversClass(SessionAuthenticator::class)]
#[CoversClass(DatabaseSessionGenerationStore::class)]
final class StandaloneEndSessionsTest extends TestCase
{
    private const string APP = __DIR__ . '/../Fixtures/EndSessionsApp';

    private string $database;

    /** @var array<string, array{StandaloneApp, array<string, string>}> browser => its application and cookies */
    private array $browsers = [];

    protected function setUp(): void
    {
        $this->database = (string) tempnam(sys_get_temp_dir(), 'middag-end-sessions-');

        $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'path' => $this->database]);
        (new DbalSchemaBuilderAdapter($connection))->createTable((new SchemaAttributeReader())->read(DatabaseSessionGenerationStore::class));
    }

    protected function tearDown(): void
    {
        $this->browsers = [];
        Clock::set(new NativeClock());
        @unlink($this->database);
        (new Filesystem())->remove(self::APP . '/var');
        AbstractFacade::clearResolvedInstances();
        AbstractFacade::setFacadeContainer(null);
        Model::unsetEventDispatcher();
        Environment::reset();
    }

    #[Test]
    public function everySessionOfOnePersonEndsAndOnlyOfThatPerson(): void
    {
        self::assertSame(200, $this->send('home', 'POST', '/login/7'));
        self::assertSame(200, $this->send('office', 'POST', '/login/7'));
        self::assertSame(200, $this->send('manager', 'POST', '/login/8'));
        self::assertSame(200, $this->send('home', 'GET', '/me'));

        self::assertSame(200, $this->send('manager', 'POST', '/people/7/end'));

        self::assertSame(401, $this->send('home', 'GET', '/me'));
        self::assertSame(401, $this->send('office', 'GET', '/me'));
        self::assertSame(200, $this->send('manager', 'GET', '/me'));
        self::assertSame(200, $this->send('home', 'POST', '/login/7'));
        self::assertSame(200, $this->send('home', 'GET', '/me'));
    }

    #[Test]
    public function aPersonEndsTheOthersAndStays(): void
    {
        $this->send('home', 'POST', '/login/7');
        $this->send('office', 'POST', '/login/7');

        self::assertSame(200, $this->send('office', 'POST', '/others/end'));

        self::assertSame(200, $this->send('office', 'GET', '/me'));
        self::assertSame(401, $this->send('home', 'GET', '/me'));
    }

    #[Test]
    public function aSessionEndsTwelveHoursAfterTheLoginEvenInUse(): void
    {
        Clock::set($clock = new MockClock());
        $this->send('home', 'POST', '/login/7');

        $clock->sleep(43_000);
        self::assertSame(200, $this->send('home', 'GET', '/me'));
        $clock->sleep(199);
        self::assertSame(200, $this->send('home', 'GET', '/me'));
        $clock->sleep(1);
        self::assertSame(401, $this->send('home', 'GET', '/me'));
        self::assertSame(200, $this->send('home', 'POST', '/login/7'));
        self::assertSame(200, $this->send('home', 'GET', '/me'));
    }

    /**
     * @param class-string<AuthenticatorInterface> $authenticator
     */
    #[Test]
    #[TestWith([SessionAuthenticator::class])]
    #[TestWith([WrappingAuthenticator::class])]
    public function theApplicationSaysHowLongASessionLasts(string $authenticator): void
    {
        Clock::set($clock = new MockClock());
        $this->browsers['home'] = [$this->app(60, $authenticator), []];
        $this->send('home', 'POST', '/login/7');

        $clock->sleep(59);
        self::assertSame(200, $this->send('home', 'GET', '/me'));
        $clock->sleep(1);
        self::assertSame(401, $this->send('home', 'GET', '/me'));
    }

    #[Test]
    public function aLifetimeThatIsNotPositiveIsRefusedByName(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('"sessionLifetime"');

        $this->app(0);
    }

    private function send(string $browser, string $method, string $path): int
    {
        [$app, $jar] = $this->browsers[$browser] ??= [$this->app(), []];

        $request = Request::create($path, $method, cookies: $jar, server: ['HTTP_ACCEPT' => 'application/json']);
        $response = $app->handle($request);
        $app->terminate($request, $response);

        foreach ($response->headers->getCookies() as $cookie) {
            $this->browsers[$browser][1][$cookie->getName()] = (string) $cookie->getValue();
        }

        return $response->getStatusCode();
    }

    /**
     * @param class-string<AuthenticatorInterface> $authenticator
     */
    private function app(int $sessionLifetime = SessionAuthenticator::DEFAULT_LIFETIME, string $authenticator = SessionAuthenticator::class): StandaloneApp
    {
        return StandaloneApp::create(
            projectDir: self::APP,
            authenticator: $authenticator,
            debug: true,
            accessDefault: AccessDefault::RequireLogin,
            environment: 'test',
            logger: new NullLogger(),
            databaseUrl: 'pdo-sqlite:///' . $this->database,
            sessionLifetime: $sessionLifetime,
        );
    }
}
