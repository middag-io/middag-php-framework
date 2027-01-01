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

use LogicException;
use Middag\Framework\Http\Security\AccessDefault;
use Middag\Framework\Kernel\Facade\AbstractFacade;
use Middag\Framework\Persistence\Model;
use Middag\Framework\Runtime\Internal\StandaloneBootstrap;
use Middag\Framework\Runtime\Internal\StandaloneSecrets;
use Middag\Framework\Runtime\NoAuthenticator;
use Middag\Framework\Runtime\StandaloneApp;
use Middag\Framework\Shared\Util\Environment;
use Middag\Framework\Tests\Fixtures\ConfiguredApp\src\RecordingLogger;
use Middag\Framework\Tests\Fixtures\ConfiguredApp\src\RecordingTransport;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\Request;

/**
 * The project's config/services.php wins over the defaults of the
 * composition, as an application's configuration wins over a bundle's.
 *
 * @internal
 */
#[CoversClass(StandaloneApp::class)]
#[CoversClass(StandaloneBootstrap::class)]
final class StandaloneProjectConfigTest extends TestCase
{
    private const string APP = __DIR__ . '/../Fixtures/ConfiguredApp';

    public static function setUpBeforeClass(): void
    {
        (new Filesystem())->remove(self::APP . '/var');
    }

    protected function setUp(): void
    {
        RecordingLogger::$messages = [];
        RecordingTransport::$sent = [];
        $this->releaseSlots();
    }

    protected function tearDown(): void
    {
        Request::setTrustedHosts([]);
        Environment::reset();
        $this->releaseSlots();
    }

    #[Test]
    public function theProjectMailerTransportAndLoggerWin(): void
    {
        $app = StandaloneApp::create(projectDir: self::APP, authenticator: NoAuthenticator::None, debug: true, accessDefault: AccessDefault::Public, environment: 'test', mailSafeAddress: 'team@example.net');

        $response = $app->handle(Request::create('/probe'));

        self::assertSame('probed', $response->getContent());
        self::assertCount(1, RecordingTransport::$sent);
        self::assertStringContainsString('Subject: probe', RecordingTransport::$sent[0]);
        self::assertStringContainsString('To: team@example.net', RecordingTransport::$sent[0]);
        self::assertContains('probe token=[REDACTED]', RecordingLogger::$messages, 'the project logger is still wrapped in the redacting logger');
    }

    /**
     * @param null|string $to the only one who receives it, or null for nobody
     */
    #[Test]
    #[DataProvider('environments')]
    public function onlyAProductionWritesToTheRealPeople(string $environment, ?string $safe, bool $isProduction, ?string $to): void
    {
        $app = StandaloneApp::create(projectDir: self::APP, authenticator: NoAuthenticator::None, debug: false, accessDefault: AccessDefault::Public, environment: $environment, trustedHosts: ['^localhost$'], mailSafeAddress: $safe);

        $options = $app->container()->get(StandaloneSecrets::SERVICE_ID);
        self::assertInstanceOf(StandaloneSecrets::class, $options);
        $destination = $options->mailDestination();

        self::assertSame($isProduction, $destination->isProduction);
        self::assertSame($to, $destination->safe?->getAddress());
    }

    /**
     * @return iterable<string, array{string, null|string, bool, null|string}>
     */
    public static function environments(): iterable
    {
        yield 'production' => ['prod', null, true, null];

        yield 'production does not look at the address' => ['prod', 'team@example.net', true, null];

        yield 'staging' => ['staging', 'team@example.net', false, 'team@example.net'];

        yield 'staging with no address' => ['staging', null, false, null];

        yield 'a machine of who develops' => ['dev', null, false, null];
    }

    #[Test]
    public function theLoggerOptionAndAProjectLoggerAreRefused(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('"logger" option');

        StandaloneApp::create(projectDir: self::APP, authenticator: NoAuthenticator::None, debug: true, accessDefault: AccessDefault::Public, environment: 'test', logger: new NullLogger());
    }

    private function releaseSlots(): void
    {
        AbstractFacade::clearResolvedInstances();
        AbstractFacade::setFacadeContainer(null);
        Model::unsetEventDispatcher();
    }
}
