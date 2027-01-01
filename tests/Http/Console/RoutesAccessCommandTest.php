<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Http\Console;

use Middag\Framework\Http\Attribute\Csrf;
use Middag\Framework\Http\Console\RoutesAccessCommand;
use Middag\Framework\Http\Contract\AuthenticatorInterface;
use Middag\Framework\Http\HttpKernelFactory;
use Middag\Framework\Http\Security\AccessRequirementReader;
use Middag\Framework\Http\Security\RouteAccessReport;
use Middag\Framework\Http\Security\RouteAccessRow;
use Middag\Framework\Tests\Http\Fixture\AccessMatrixController;
use Middag\Framework\Tests\Http\Fixture\AuthResolution\InterfaceGuardedController;
use Middag\Framework\Tests\Http\Support\StubAuthenticator;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;

/**
 * `middag:routes:access` prints the access every route answers, so a consumer
 * can compare before and after an authenticator is bound.
 *
 * @internal
 */
#[CoversClass(RoutesAccessCommand::class)]
#[CoversClass(RouteAccessReport::class)]
#[CoversClass(RouteAccessRow::class)]
final class RoutesAccessCommandTest extends TestCase
{
    #[Test]
    public function changedListsRoutesWithDefaultSource(): void
    {
        $tester = $this->tester(true);
        $exit = $tester->execute(['--changed' => true, '--format' => 'json']);

        self::assertSame(0, $exit);

        $routes = json_decode($tester->getDisplay(), true, 512, JSON_THROW_ON_ERROR)['routes'];
        self::assertCount(1, $routes);
        self::assertSame('undeclared', $routes[0]['name']);
        self::assertSame('default', $routes[0]['source']);
        self::assertSame('login', $routes[0]['access'], 'with an authenticator the default is login');

        // Without one the same route is public: it is the route whose access changes.
        $tester = $this->tester(false);
        $tester->execute(['--changed' => true, '--format' => 'json']);

        $routes = json_decode($tester->getDisplay(), true, 512, JSON_THROW_ON_ERROR)['routes'];
        self::assertSame(['undeclared'], array_column($routes, 'name'));
        self::assertSame('public', $routes[0]['access']);
    }

    #[Test]
    public function strictExitsWithOneWhenARouteDependsOnTheDefault(): void
    {
        $tester = $this->tester(true);

        self::assertSame(1, $tester->execute(['--changed' => true, '--strict' => true]));
        self::assertSame(1, $tester->execute(['--strict' => true]));
        self::assertSame(0, $tester->execute(['--changed' => true]));

        $explicit = new RouteCollection();
        $explicit->add('optOut', new Route('/open', ['_controller' => [AccessMatrixController::class, 'optOut']]));
        $explicit->add('login', new Route('/login-area', ['_controller' => [AccessMatrixController::class, 'login']]));

        $tester = new CommandTester(new RoutesAccessCommand($explicit, new AccessRequirementReader(), true));
        self::assertSame(0, $tester->execute(['--changed' => true, '--strict' => true]), 'every route declares its access');
    }

    #[Test]
    public function theReportListsEveryRouteWithItsAccessSortedByName(): void
    {
        $rows = RouteAccessReport::fromRoutes($this->routes(), new AccessRequirementReader(), true);

        self::assertContainsOnlyInstancesOf(RouteAccessRow::class, $rows);
        self::assertSame(['broken', 'capability', 'login', 'optOut', 'undeclared'], array_column(array_map(static fn (RouteAccessRow $row): array => $row->toArray(), $rows), 'name'));

        $byName = [];

        foreach ($rows as $row) {
            $byName[$row->name] = $row;
        }

        self::assertSame(['login', 'declared'], [$byName['login']->access, $byName['login']->source]);
        self::assertSame(['login+capability', 'declared'], [$byName['capability']->access, $byName['capability']->source]);
        self::assertSame(['site:manage'], $byName['capability']->capabilities);
        self::assertSame(['public', 'opt-out'], [$byName['optOut']->access, $byName['optOut']->source]);
        self::assertSame(['login', 'default'], [$byName['undeclared']->access, $byName['undeclared']->source]);
        self::assertSame(AccessMatrixController::class . '::login', $byName['login']->action);
        self::assertSame(['unreadable', 'unreadable'], [$byName['broken']->access, $byName['broken']->source], 'an action whose access cannot be read is reported, not hidden');
    }

    #[Test]
    public function theTableAndTheJsonAreStable(): void
    {
        $tester = $this->tester(true);

        $tester->execute(['--format' => 'json']);

        $first = $tester->getDisplay();
        $tester->execute(['--format' => 'json']);
        self::assertSame($first, $tester->getDisplay());

        $tester->execute([]);
        self::assertStringContainsString('login+capability', $tester->getDisplay());
        self::assertStringContainsString('site:manage', $tester->getDisplay());

        self::assertSame(2, $tester->execute(['--format' => 'xml']));
    }

    #[Test]
    public function theFactoryRegistersTheCommandWhenConsoleIsInstalled(): void
    {
        $container = new ContainerBuilder();
        $container->register(AuthenticatorInterface::class, StubAuthenticator::class);
        HttpKernelFactory::register($container);

        $definition = $container->getDefinition('middag.command.routes_access');

        self::assertSame(RoutesAccessCommand::class, $definition->getClass());
        self::assertSame([['command' => 'middag:routes:access']], $definition->getTag('console.command'));
        self::assertTrue($definition->getArgument('$authenticatorBound'), 'the command knows an authenticator is bound');
    }

    #[Test]
    public function theCsrfColumnIsCheckedExemptOrNone(): void
    {
        $routes = new RouteCollection();
        $routes->add('checked', new Route('/checked', ['_controller' => [AccessMatrixController::class, 'login']]));
        $routes->add('exempt', new Route('/hook', ['_controller' => #[Csrf(disabled: true)] static fn (): null => null]));

        $byName = static function (array $rows): array {
            $byName = [];

            foreach ($rows as $row) {
                $byName[$row->name] = $row->csrf;
            }

            return $byName;
        };

        self::assertSame(['checked' => 'checked', 'exempt' => 'exempt'], $byName(RouteAccessReport::fromRoutes($routes, new AccessRequirementReader(), true)), 'an authenticator is bound');
        self::assertSame(['checked' => 'checked', 'exempt' => 'exempt'], $byName(RouteAccessReport::fromRoutes($routes, new AccessRequirementReader(), false, true)), 'a session alone is enough');
        self::assertSame(['checked' => 'none', 'exempt' => 'none'], $byName(RouteAccessReport::fromRoutes($routes, new AccessRequirementReader(), false, false)), 'no authenticator and no session: no CSRF step');
    }

    #[Test]
    public function theCsrfColumnIsInTheJsonAndTheTable(): void
    {
        $routes = new RouteCollection();
        $routes->add('exempt', new Route('/hook', ['_controller' => #[Csrf(disabled: true)] static fn (): null => null]));

        $tester = new CommandTester(new RoutesAccessCommand($routes, new AccessRequirementReader(), false, true));

        $tester->execute(['--format' => 'json']);
        self::assertSame('exempt', json_decode($tester->getDisplay(), true, 512, JSON_THROW_ON_ERROR)['routes'][0]['csrf']);

        $tester->execute([]);
        self::assertStringContainsString('CSRF', $tester->getDisplay());
        self::assertStringContainsString('exempt', $tester->getDisplay());
    }

    #[Test]
    public function strictPrintsTheExemptRoutesAndDoesNotFailForThem(): void
    {
        $routes = new RouteCollection();
        $routes->add('webhook', new Route('/hook', ['_controller' => #[Csrf(disabled: true)] static fn (): null => null]));
        $routes->add('login', new Route('/login-area', ['_controller' => [AccessMatrixController::class, 'login']]));

        $tester = new CommandTester(new RoutesAccessCommand($routes, new AccessRequirementReader(), true, true));

        $exit = $tester->execute(['--strict' => true, '--format' => 'json']);

        self::assertStringContainsString('CSRF exempt: webhook (/hook)', $tester->getDisplay());
        self::assertStringNotContainsString('CSRF exempt: login', $tester->getDisplay());
        self::assertSame(1, $exit, 'the closure declares no access, so it depends on the default; the exemption alone does not fail');

        $explicit = new RouteCollection();
        $explicit->add('login', new Route('/login-area', ['_controller' => [AccessMatrixController::class, 'login']]));

        $tester = new CommandTester(new RoutesAccessCommand($explicit, new AccessRequirementReader(), true, true));
        self::assertSame(0, $tester->execute(['--strict' => true]));
        self::assertStringNotContainsString('CSRF exempt', $tester->getDisplay());
    }

    private function tester(bool $authenticatorBound): CommandTester
    {
        return new CommandTester(new RoutesAccessCommand($this->routes(), new AccessRequirementReader(), $authenticatorBound));
    }

    private function routes(): RouteCollection
    {
        $routes = new RouteCollection();

        foreach (['undeclared', 'login', 'optOut', 'capability'] as $action) {
            $routes->add($action, new Route('/' . $action, ['_controller' => [AccessMatrixController::class, $action]], methods: ['GET']));
        }

        $routes->add('broken', new Route('/broken', ['_controller' => [InterfaceGuardedController::class, 'act']]));

        return $routes;
    }
}
