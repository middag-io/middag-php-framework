<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Kernel\Bootstrap;

use Middag\Framework\Kernel\Bootstrap\BootIsolateFailurePolicy;
use Middag\Framework\Kernel\Contract\ModuleInterface;
use Middag\Framework\Tests\Bus\Command\Fixture\RecordingLogger;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use RuntimeException;

/**
 * @internal
 */
#[CoversClass(BootIsolateFailurePolicy::class)]
final class BootIsolateFailurePolicyTest extends TestCase
{
    public function testAThirdPartyModuleIsIsolatedAndTheLineSaysWhoseItIs(): void
    {
        $logger = new RecordingLogger();
        $module = $this->fakeModule('billing');

        // Must NOT throw: the start goes on with the remaining modules.
        (new BootIsolateFailurePolicy($logger, thirdParty: [$module::class]))->handle($module, new RuntimeException('boom'));

        self::assertCount(1, $logger->records);
        self::assertSame('critical', $logger->records[0]['level']);
        self::assertStringContainsString('was isolated', $logger->records[0]['message']);
        self::assertSame('billing', $logger->records[0]['context']['module']);
        self::assertSame('third party', $logger->records[0]['context']['owner']);
        self::assertSame('boom', $logger->records[0]['context']['message']);
    }

    public function testAModuleOfTheApplicationStopsTheStartAndTheLineSaysWhoseItIs(): void
    {
        $logger = new RecordingLogger();
        $failure = new RuntimeException('boom');

        try {
            (new BootIsolateFailurePolicy($logger))->handle($this->fakeModule('billing'), $failure);
            self::fail('with no list, every module is of the application');
        } catch (RuntimeException $runtimeException) {
            self::assertSame($failure, $runtimeException);
        }

        self::assertCount(1, $logger->records);
        self::assertStringContainsString('stopped the start', $logger->records[0]['message']);
        self::assertSame('application', $logger->records[0]['context']['owner']);
    }

    public function testAProductMayIsolateItsOwnModulesToo(): void
    {
        $logger = new RecordingLogger();

        (new BootIsolateFailurePolicy($logger, isolateOurs: true))->handle($this->fakeModule('billing'), new RuntimeException('boom'));

        self::assertSame('application', $logger->records[0]['context']['owner']);
        self::assertStringContainsString('was isolated', $logger->records[0]['message']);
    }

    private function fakeModule(string $name): ModuleInterface
    {
        return new readonly class($name) implements ModuleInterface {
            public function __construct(private string $name) {}

            public function getName(): string
            {
                return $this->name;
            }

            public function getLabel(): string
            {
                return $this->name;
            }

            public function getVersion(): string
            {
                return '1.0.0';
            }

            public function getDependencies(): array
            {
                return [];
            }

            public function register(ContainerInterface $container): void {}

            public function boot(): void {}

            public function isEnabled(): bool
            {
                return true;
            }

            public function isAvailable(): bool
            {
                return true;
            }
        };
    }
}
