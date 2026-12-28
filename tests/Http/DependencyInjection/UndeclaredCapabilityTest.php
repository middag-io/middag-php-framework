<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Http\DependencyInjection;

use LogicException;
use Middag\Framework\Http\Contract\AuthenticatorInterface;
use Middag\Framework\Http\Contract\CapabilityCheckerInterface;
use Middag\Framework\Http\HttpKernelFactory;
use Middag\Framework\Kernel\Container\KernelPasses;
use Middag\Framework\Shared\Util\Environment;
use Middag\Framework\Tests\Http\Fixture\CapabilityRoutesController;
use Middag\Framework\Tests\Http\Support\DeclaringCapabilityChecker;
use Middag\Framework\Tests\Http\Support\KernelHarness;
use Middag\Framework\Tests\Http\Support\StubAuthenticator;
use Middag\Framework\Tests\Http\Support\StubCapabilityChecker;
use Middag\Framework\Tests\Http\Support\StubCsrfVerifier;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Stringable;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Dumper\PhpDumper;
use Symfony\Component\HttpFoundation\Request;

/**
 * A route whose capability nobody declares stops the start in `dev` and in
 * `test`. In production only that page is refused, with a warning in the log.
 *
 * @internal
 */
final class UndeclaredCapabilityTest extends TestCase
{
    protected function tearDown(): void
    {
        Environment::reset();
    }

    #[Test]
    #[DataProvider('environmentsThatStop')]
    public function theStartStopsAndNamesEveryRouteAndItsKey(string $environment): void
    {
        $harness = $this->harness(new DeclaringCapabilityChecker(['reports.view']), $environment)->build();

        try {
            $harness->kernel();
            self::fail('The start must stop: two routes require a capability that nobody declares.');
        } catch (LogicException $logicException) {
            $message = $logicException->getMessage();

            self::assertStringContainsString('route "edit_page", action ' . CapabilityRoutesController::class . '::edit() requires "reports.edti"', $message);
            self::assertStringContainsString('route "discount_page", action ' . CapabilityRoutesController::class . '::discount() requires "give.50%off%now"', $message);
            self::assertStringNotContainsString('view_page', $message);
        }

        // The refusal is not a one-time thing: the kernel is not kept half built.
        $this->expectException(LogicException::class);
        $harness->kernel();
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function environmentsThatStop(): iterable
    {
        yield 'test' => ['test'];

        yield 'dev' => ['dev'];

        yield 'an alias' => ['development'];
    }

    #[Test]
    public function theCheckerIsAskedAtTheStartWithNoRequestAndNoUser(): void
    {
        $checker = new DeclaringCapabilityChecker(['reports.view', 'reports.edti', 'give.50%off%now']);
        $harness = $this->harness($checker, 'test', loggedIn: false)->build();

        $harness->kernel();

        self::assertSame(['reports.view', 'reports.edti', 'give.50%off%now'], $checker->askedToDeclare);
    }

    #[Test]
    public function theEnvironmentTheHostReportedCountsWhenTheContainerSaysNone(): void
    {
        Environment::reportHostHint('development');
        $harness = $this->harness(new DeclaringCapabilityChecker(), null)->build();

        $this->expectException(LogicException::class);

        $harness->kernel();
    }

    #[Test]
    public function inProductionOnlyThatPageIsRefusedWithAWarning(): void
    {
        $logger = new class extends AbstractLogger {
            /** @var list<array{mixed, array<mixed>}> */
            public array $records = [];

            public function log(mixed $level, string|Stringable $message, array $context = []): void
            {
                $this->records[] = [$level, $context];
            }
        };
        $harness = $this->harness(new DeclaringCapabilityChecker(['reports.view']), 'prod')->logger($logger);

        self::assertSame(200, $harness->handleRequest(Request::create('/view'))->getStatusCode());
        self::assertSame([], $logger->records);

        self::assertSame(403, $harness->handleRequest(Request::create('/edit'))->getStatusCode());

        $warnings = array_values(array_filter($logger->records, static fn (array $record): bool => 'warning' === $record[0] && isset($record[1]['capability'])));
        self::assertCount(1, $warnings);
        self::assertSame('reports.edti', $warnings[0][1]['capability']);
        self::assertSame('/edit', $warnings[0][1]['path']);
    }

    #[Test]
    public function aCheckerThatDeclaresNothingBehavesAsBefore(): void
    {
        $harness = $this->harness(new StubCapabilityChecker(['reports.view']), 'test')->build();

        self::assertNull($harness->container()->getDefinition(HttpKernelFactory::KERNEL_ID)->getConfigurator(), 'the checker is not built for the check');
        self::assertSame(200, $harness->handleRequest(Request::create('/view'))->getStatusCode());
        self::assertSame(403, $harness->handleRequest(Request::create('/edit'))->getStatusCode());
    }

    #[Test]
    public function aDecoratorThatDeclaresIsAsked(): void
    {
        $container = $this->container(new Definition(StubCapabilityChecker::class));
        $container->register('app.declaring_checker', DeclaringCapabilityChecker::class)
            ->setDecoratedService(CapabilityCheckerInterface::class);
        $container->compile();

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('view_page');

        $container->get(HttpKernelFactory::KERNEL_ID);
    }

    #[Test]
    public function aDumpedContainerStopsToo(): void
    {
        $container = $this->container(new Definition(DeclaringCapabilityChecker::class, [['reports.view']]));
        $container->compile();

        $class = 'UndeclaredCapabilityDump' . bin2hex(random_bytes(4));
        $code = (new PhpDumper($container))->dump(['class' => $class]);
        self::assertIsString($code);
        eval('?>' . $code);
        $dumped = new $class();
        self::assertInstanceOf(Container::class, $dumped);

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('requires "give.50%off%now"');

        $dumped->get(HttpKernelFactory::KERNEL_ID);
    }

    /**
     * A container of the test environment that builds its own checker.
     */
    private function container(Definition $checker): ContainerBuilder
    {
        $container = new ContainerBuilder();
        $container->setParameter('kernel.environment', 'test');
        $container->register(CapabilityRoutesController::class, CapabilityRoutesController::class)->addTag('controller.service_arguments');
        $container->register(AuthenticatorInterface::class, StubAuthenticator::class)->setArguments([true]);
        $container->setDefinition(CapabilityCheckerInterface::class, $checker);
        StubCsrfVerifier::bindWhenMissing($container, AuthenticatorInterface::class);
        KernelPasses::register($container);

        return $container;
    }

    private function harness(CapabilityCheckerInterface $checker, ?string $environment, bool $loggedIn = true): KernelHarness
    {
        return KernelHarness::create()
            ->controller(CapabilityRoutesController::class)
            ->route('view_page', '/view', [CapabilityRoutesController::class, 'view'])
            ->route('edit_page', '/edit', [CapabilityRoutesController::class, 'edit'])
            ->route('discount_page', '/discount', [CapabilityRoutesController::class, 'discount'])
            ->authenticator(new StubAuthenticator($loggedIn))
            ->service(CapabilityCheckerInterface::class, $checker)
            ->configure(static function (ContainerBuilder $container) use ($environment): void {
                if (null !== $environment) {
                    $container->setParameter('kernel.environment', $environment);
                }
            });
    }
}
