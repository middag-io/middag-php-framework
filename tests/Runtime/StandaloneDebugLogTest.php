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
use Middag\Framework\Kernel\Facade\AbstractFacade;
use Middag\Framework\Logging\Console\DebugLogCommand;
use Middag\Framework\Persistence\Model;
use Middag\Framework\Runtime\NoAuthenticator;
use Middag\Framework\Runtime\StandaloneApp;
use Middag\Framework\Shared\Util\Environment;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\HttpFoundation\Request;

/**
 * The console turns the detailed log on, and an application that is another
 * process writes it.
 *
 * @internal
 */
#[CoversClass(StandaloneApp::class)]
#[CoversClass(DebugLogCommand::class)]
final class StandaloneDebugLogTest extends TestCase
{
    private string $file;

    private string $before;

    protected function setUp(): void
    {
        $this->file = (string) tempnam(sys_get_temp_dir(), 'middag_debug_log_');
        $this->before = (string) ini_set('error_log', $this->file);
    }

    protected function tearDown(): void
    {
        $this->release();
        ini_set('error_log', $this->before);
        unlink($this->file);
    }

    #[Test]
    public function theDefaultLoggerWritesTheDetailsOnlyWhileTheyAreOn(): void
    {
        self::assertSame(Command::SUCCESS, $this->command(['part' => 'app', '--off' => true])->getStatusCode());
        $this->logger()->debug('before');

        $on = $this->command(['part' => 'app', '--minutes' => '30']);
        self::assertSame(Command::SUCCESS, $on->getStatusCode());
        self::assertStringContainsString('"app" is on until', $on->getDisplay());
        $this->logger()->debug('during');

        $this->command(['part' => 'app', '--off' => true]);
        $this->logger()->debug('after');
        $this->logger()->warning('kept');

        $lines = (string) file_get_contents($this->file);
        self::assertStringContainsString('app.DEBUG: during', $lines);
        self::assertStringContainsString('app.WARNING: kept', $lines);
        self::assertStringNotContainsString('before', $lines);
        self::assertStringNotContainsString('after', $lines);
    }

    /**
     * The channels of the default factory go nowhere, and the default logger does not.
     */
    #[Test]
    public function theCommandSaysWhenNobodyWritesThePart(): void
    {
        self::assertStringContainsString('No line will be written', $this->command(['part' => 'orders', '--minutes' => '30'])->getDisplay());
        self::assertStringNotContainsString('No line will be written', $this->command(['part' => 'app', '--minutes' => '30'])->getDisplay());
        $this->command(['part' => 'orders', '--off' => true]);
        $this->command(['part' => 'app', '--off' => true]);
    }

    /**
     * A logger that the application gives has its own level, as the one of a host has.
     */
    #[Test]
    public function theCommandRefusesAppWhenTheDefaultLoggerIsNotOurs(): void
    {
        $app = $this->command(['part' => 'app', '--minutes' => '30'], new NullLogger());

        self::assertSame(Command::INVALID, $app->getStatusCode());
        self::assertStringNotContainsString('is on until', $app->getDisplay());
        self::assertSame(Command::SUCCESS, $this->command(['part' => 'orders', '--minutes' => '30'], new NullLogger())->getStatusCode());
        $this->command(['part' => 'orders', '--off' => true]);
    }

    /**
     * @param array<string, string> $input
     */
    #[Test]
    #[DataProvider('refused')]
    public function theCommandNeedsATimeOfUpToAnHour(array $input): void
    {
        $tester = $this->command(['part' => 'app'] + $input);

        self::assertSame(Command::INVALID, $tester->getStatusCode());
        self::assertStringContainsString('from 1 to', $tester->getDisplay());
    }

    /**
     * @return iterable<string, array{array<string, string>}>
     */
    public static function refused(): iterable
    {
        yield 'no time' => [[]];

        yield 'more than an hour' => [['--minutes' => '61']];

        yield 'no number' => [['--minutes' => 'all']];

        yield 'nothing' => [['--minutes' => '0']];
    }

    /**
     * @param array<string, mixed> $input
     */
    private function command(array $input, ?LoggerInterface $logger = null): CommandTester
    {
        $tester = new CommandTester($this->app($logger)->console()->find('middag:log:debug'));
        $tester->execute($input);

        return $tester;
    }

    private function logger(): LoggerInterface
    {
        $logger = $this->app()->container()->get(LoggerInterface::class);
        self::assertInstanceOf(LoggerInterface::class, $logger);

        return $logger;
    }

    private function app(?LoggerInterface $logger = null): StandaloneApp
    {
        $this->release();

        return StandaloneApp::create(
            projectDir: __DIR__ . '/../Fixtures/App',
            authenticator: NoAuthenticator::None,
            debug: false,
            accessDefault: AccessDefault::Public,
            environment: 'prod',
            trustedHosts: ['^localhost$'],
            logger: $logger,
        );
    }

    private function release(): void
    {
        Request::setTrustedProxies([], -1);
        Request::setTrustedHosts([]);
        Environment::reset();
        AbstractFacade::clearResolvedInstances();
        AbstractFacade::setFacadeContainer(null);
        Model::unsetEventDispatcher();
    }
}
