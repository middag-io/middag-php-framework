<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Kernel;

use InvalidArgumentException;
use Middag\Framework\Http\Security\AccessDefault;
use Middag\Framework\Kernel\Container\DefinitionErrorsPass;
use Middag\Framework\Kernel\Container\KernelPasses;
use Middag\Framework\Kernel\Container\MissingReferencesPass;
use Middag\Framework\Kernel\FrameworkDefaults;
use Middag\Framework\Kernel\StartErrors;
use Middag\Framework\Runtime\NoAuthenticator;
use Middag\Framework\Runtime\StandaloneApp;
use Middag\Framework\Shared\Util\Environment;
use Middag\Framework\Tests\Kernel\Fixture\StartErrors\FilesInterface;
use Middag\Framework\Tests\Kernel\Fixture\StartErrors\Home;
use Middag\Framework\Tests\Kernel\Fixture\StartErrors\MailerInterface;
use Middag\Framework\Tests\Kernel\Fixture\StartErrors\MembersController;
use Middag\Framework\Tests\Kernel\Fixture\StartErrors\Store;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use stdClass;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Exception\RuntimeException;
use Symfony\Component\DependencyInjection\Exception\ServiceNotFoundException;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\HttpFoundation\Request;

/**
 * Everything that is wrong in the configuration is told at once, with the name
 * of who needs what is missing.
 *
 * @internal
 */
#[CoversClass(StartErrors::class)]
#[CoversClass(MissingReferencesPass::class)]
#[CoversClass(DefinitionErrorsPass::class)]
#[CoversClass(StandaloneApp::class)]
final class StartErrorsTest extends TestCase
{
    protected function tearDown(): void
    {
        Request::setTrustedHosts([]);
        Environment::reset();
    }

    #[Test]
    public function everyWrongOptionIsToldInOneError(): void
    {
        $message = $this->refusal([
            'debug' => false,
            'accessDefault' => AccessDefault::RequireLogin,
            'environment' => 'prod',
            'trustedHosts' => [''],
            'trustedProxies' => ['*', 'REMOTE_ADDR'],
            'transports' => ['async' => 'doctrine://default', 'empty' => ''],
            'failureTransport' => '',
            'databaseUrl' => '',
            'mailerDsn' => ' ',
            'scheduleTimezone' => '',
            'sessionLifetime' => 0,
            'storageDirectory' => '',
            'modules' => ['App\Missing', stdClass::class],
        ]);

        self::assertStringContainsString('The configuration has 13 errors:', $message);

        foreach ([
            '"accessDefault"', '"trustedHosts" option is required', 'cannot hold "*"', 'cannot hold "REMOTE_ADDR"',
            'needs the "databaseUrl" option', '"empty" has an empty DSN', '"failureTransport" option is required',
            '"mailerDsn" option is empty', '"scheduleTimezone"', '"sessionLifetime"', '"storageDirectory"',
            '"App\Missing" is not a class', '"stdClass" must be a concrete class',
        ] as $expected) {
            self::assertStringContainsString($expected, $message);
        }
    }

    #[Test]
    public function oneErrorIsThrownAsItIs(): void
    {
        self::assertSame('The "sessionLifetime" option must be at least one second.', $this->refusal(['sessionLifetime' => 0]));
    }

    #[Test]
    public function everyMissingPieceOfTheCompileIsToldInOneErrorWithWhoNeedsIt(): void
    {
        $builder = $this->builder();
        $builder->register(Home::class, Home::class)->setAutowired(true)->setPublic(true);
        $builder->register(Store::class, Store::class)->setAutowired(true)->setPublic(true);
        $builder->register('app.report', stdClass::class)->setProperty('clock', new Reference('app.no_clock'))->setPublic(true);
        $builder->register('app.unused', stdClass::class)->setProperty('clock', new Reference('app.unused_clock'));
        $builder->register(MembersController::class, MembersController::class)->addTag('controller.service_arguments');
        KernelPasses::register($builder);

        try {
            $builder->compile();
            self::fail('The compile must stop.');
        } catch (InvalidArgumentException $invalidArgumentException) {
            $message = $invalidArgumentException->getMessage();
        }

        self::assertStringContainsString('The configuration has 4 errors:', $message);
        self::assertStringContainsString('route "members"', $message);
        self::assertStringContainsString('service "app.report" has a dependency on a non-existent service "app.no_clock"', $message);
        self::assertMatchesRegularExpression('/' . preg_quote(Home::class, '/') . '.*' . preg_quote(MailerInterface::class, '/') . '/', $message);
        self::assertMatchesRegularExpression('/' . preg_quote(Store::class, '/') . '.*' . preg_quote(FilesInterface::class, '/') . '/', $message);
        self::assertStringNotContainsString('app.unused_clock', $message, 'a service that nothing uses is removed, and stops nothing');
    }

    #[Test]
    public function oneMissingPieceKeepsTheExceptionOfSymfony(): void
    {
        $reference = $this->builder();
        $reference->register('app.report', stdClass::class)->setProperty('clock', new Reference('app.no_clock'))->setPublic(true);
        KernelPasses::register($reference);

        try {
            $reference->compile();
            self::fail('The compile must stop.');
        } catch (ServiceNotFoundException $serviceNotFoundException) {
            self::assertSame('app.no_clock', $serviceNotFoundException->getId());
        }

        $autowired = $this->builder();
        $autowired->register(Home::class, Home::class)->setAutowired(true)->setPublic(true);
        KernelPasses::register($autowired);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage(MailerInterface::class);
        $autowired->compile();
    }

    private function builder(): ContainerBuilder
    {
        $builder = new ContainerBuilder();
        FrameworkDefaults::register($builder);

        return $builder;
    }

    /**
     * @param array<string, mixed> $options
     */
    private function refusal(array $options): string
    {
        try {
            StandaloneApp::create(...$options + [
                'projectDir' => __DIR__ . '/../Fixtures/App',
                'debug' => true,
                'authenticator' => NoAuthenticator::None,
                'accessDefault' => AccessDefault::Public,
                'environment' => 'test',
            ]);
        } catch (InvalidArgumentException $invalidArgumentException) {
            self::assertSame(Environment::ENV_PROD, Environment::getEnvironment(), 'a refused start leaves no hint');

            return $invalidArgumentException->getMessage();
        }

        self::fail('The start must stop.');
    }
}
