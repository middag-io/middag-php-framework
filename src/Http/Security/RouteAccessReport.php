<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Http\Security;

use Closure;
use LogicException;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;

/**
 * The access every route answers, read with the same
 * {@see AccessRequirementReader} the gate uses (FW-020, Route access report).
 *
 * A host without Symfony Console calls it directly; the console command
 * `middag:routes:access` prints it. The rows are sorted by route name, so the
 * JSON of two runs can be compared in CI.
 *
 * The report does not show the CSRF state: CSRF is checked where it was before
 * the gate takes it over, and its state joins the report then.
 *
 * @api
 */
final class RouteAccessReport
{
    private function __construct() {}

    /**
     * @param bool $authenticatorBound whether an authenticator is bound: a route that declares nothing is then login-required, else public
     * @param bool $sessionBound       whether a session is bound; with an authenticator it decides whether the CSRF step applies ({@see AccessGate::csrfApplies()})
     *
     * @return list<RouteAccessRow>
     */
    public static function fromRoutes(RouteCollection $routes, AccessRequirementReader $reader, bool $authenticatorBound, bool $sessionBound = false): array
    {
        $rows = [];

        foreach ($routes->all() as $name => $route) {
            $rows[] = self::row((string) $name, $route, $reader, $authenticatorBound, $sessionBound);
        }

        usort($rows, static fn (RouteAccessRow $a, RouteAccessRow $b): int => $a->name <=> $b->name);

        return $rows;
    }

    private static function row(string $name, Route $route, AccessRequirementReader $reader, bool $authenticatorBound, bool $sessionBound): RouteAccessRow
    {
        $controller = $route->getDefault('_controller');
        $action = self::describe($controller);

        try {
            $requirements = $reader->forCallable(self::callable($controller));
        } catch (LogicException) {
            return new RouteAccessRow($name, $route->getPath(), array_values($route->getMethods()), $action, 'unreadable', 'unreadable', [], 'unreadable');
        }

        [$access, $source] = match ($requirements->source) {
            AccessSource::OptOut => ['public', 'opt-out'],
            AccessSource::Declared => [[] === $requirements->requirements ? 'login' : 'login+capability', 'declared'],
            AccessSource::Undeclared => [$authenticatorBound ? 'login' : 'public', 'default'],
        };

        $csrf = match (true) {
            !AccessGate::csrfApplies($authenticatorBound, $sessionBound) => RouteAccessRow::CSRF_NONE,
            $requirements->csrfExempt => RouteAccessRow::CSRF_EXEMPT,
            default => RouteAccessRow::CSRF_CHECKED,
        };

        return new RouteAccessRow($name, $route->getPath(), array_values($route->getMethods()), $action, $access, $source, $requirements->capabilityKeys(), $csrf);
    }

    private static function callable(mixed $controller): mixed
    {
        if (is_string($controller) && !str_contains($controller, '::') && class_exists($controller)) {
            return [$controller, '__invoke'];
        }

        return $controller;
    }

    private static function describe(mixed $controller): string
    {
        return match (true) {
            is_string($controller) => $controller,
            is_array($controller) && isset($controller[0], $controller[1]) && is_string($controller[1]) => (is_object($controller[0]) ? $controller[0]::class : (string) $controller[0]) . '::' . $controller[1],
            $controller instanceof Closure => 'Closure',
            is_object($controller) => $controller::class . '::__invoke',
            default => 'unknown',
        };
    }
}
