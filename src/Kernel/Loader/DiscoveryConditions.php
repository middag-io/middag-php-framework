<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Kernel\Loader;

use Middag\Framework\Kernel\ServiceProvider;
use Middag\Framework\Shared\Util\Environment;
use ReflectionAttribute;
use ReflectionClass;
use Symfony\Component\DependencyInjection\Attribute\Exclude;
use Symfony\Component\DependencyInjection\Attribute\When;
use Symfony\Component\DependencyInjection\Attribute\WhenNot;
use Symfony\Component\DependencyInjection\Exception\LogicException;

/**
 * The loader-level DI attributes that decide whether a discovered class
 * becomes a service, read the way Symfony's `FileLoader::registerClasses()`
 * reads them: `#[Exclude]` always skips the class; `#[When]` keeps it only in
 * one of the named environments; `#[WhenNot]` skips it in the named ones.
 * Both on one class is an error, as in Symfony.
 *
 * The environment is the framework's {@see Environment::getEnvironment()}
 * (`dev`, `test` or `prod`, Symfony's names).
 *
 * Used by {@see ServiceProvider}.
 *
 * @internal
 */
final class DiscoveryConditions
{
    /**
     * @param ReflectionClass<object> $class
     */
    public static function isExcluded(ReflectionClass $class, string $environment): bool
    {
        if ($class->getAttributes(Exclude::class) !== []) {
            return true;
        }

        $when = $class->getAttributes(When::class, ReflectionAttribute::IS_INSTANCEOF);
        $whenNot = $class->getAttributes(WhenNot::class, ReflectionAttribute::IS_INSTANCEOF);

        if ($when !== [] && $whenNot !== []) {
            throw new LogicException(sprintf('The "%s" class cannot have both #[When] and #[WhenNot] attributes.', $class->getName()));
        }

        if ($when !== []) {
            foreach ($when as $attribute) {
                if (self::matches($attribute->newInstance()->env, $environment)) {
                    return false;
                }
            }

            return true;
        }

        foreach ($whenNot as $attribute) {
            if (self::matches($attribute->newInstance()->env, $environment)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Does the environment named in an attribute denote $environment? An
     * unknown name never matches.
     */
    public static function matches(string $named, string $environment): bool
    {
        return self::normalize($named) === $environment;
    }

    /**
     * Maps any host or environment value to `dev`, `test` or `prod`, or to
     * null when the value is unknown (case-insensitive, trimmed).
     */
    public static function normalize(string $value): ?string
    {
        return match (strtolower(trim($value))) {
            'dev', 'development', 'local', 'debug' => Environment::ENV_DEV,
            'test', 'testing', 'ci' => Environment::ENV_TEST,
            'prod', 'production', 'staging' => Environment::ENV_PROD,
            default => null,
        };
    }
}
