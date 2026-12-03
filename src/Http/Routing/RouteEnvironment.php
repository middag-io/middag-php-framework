<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Http\Routing;

use Middag\Framework\Shared\Util\Environment;

/**
 * Maps the framework environment to the short names `#[Route(env: ...)]`
 * uses, as Symfony's kernel environments do.
 *
 * | Framework environment | Route env |
 * |-----------------------|-----------|
 * | `development`         | `dev`     |
 * | `testing`             | `test`    |
 * | `production`          | `prod`    |
 *
 * {@see RouteLoader} receives the result as its `env`: a route or class that
 * declares `env` is loaded only when one of its values equals it.
 *
 * @internal
 */
final class RouteEnvironment
{
    public const string DEV = 'dev';

    public const string TEST = 'test';

    public const string PROD = 'prod';

    /**
     * The route env for a framework environment name; any other name maps to
     * `prod`, the framework's own fallback environment.
     */
    public static function fromFrameworkEnvironment(string $environment): string
    {
        return match ($environment) {
            Environment::ENV_DEVELOPMENT => self::DEV,
            Environment::ENV_TESTING => self::TEST,
            default => self::PROD,
        };
    }

    /**
     * The route env for the framework's current {@see Environment::getEnvironment()}.
     */
    public static function current(): string
    {
        return self::fromFrameworkEnvironment(Environment::getEnvironment());
    }
}
