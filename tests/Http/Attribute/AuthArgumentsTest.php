<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Http\Attribute;

use Middag\Framework\Http\Attribute\Auth;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionParameter;

/**
 * `#[Auth]` takes the declaration of login and capabilities and nothing that
 * `#[IsGranted]` adds: each of those has a reason in FW-002 and a place where
 * it belongs instead.
 *
 * @internal
 */
#[CoversClass(Auth::class)]
final class AuthArgumentsTest extends TestCase
{
    #[Test]
    public function hasNoIsGrantedOnlyArguments(): void
    {
        $parameters = array_map(
            static fn (ReflectionParameter $parameter): string => $parameter->getName(),
            (new ReflectionClass(Auth::class))->getConstructor()?->getParameters() ?? [],
        );

        foreach (['subject', 'message', 'statusCode', 'exceptionCode', 'methods', 'validationFailedStatusCode'] as $argument) {
            self::assertNotContains($argument, $parameters, $argument . ' belongs to #[IsGranted], not to #[Auth]');
        }

        self::assertSame(['login', 'capabilities', 'context', 'instanceId', 'requirements'], $parameters);
    }
}
