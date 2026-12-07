<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Http\ArgumentResolver;

use Middag\Framework\Tests\Http\ArgumentResolver\Fixture\Greeter;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Controller\ValueResolverInterface;
use Symfony\Component\HttpKernel\ControllerMetadata\ArgumentMetadata;

/**
 * A component resolver for the extension tests.
 */
final class GreeterValueResolver implements ValueResolverInterface
{
    /** How many times the resolver was asked, for the refusal-order proofs. */
    public static int $calls = 0;

    public function resolve(Request $request, ArgumentMetadata $argument): array
    {
        ++self::$calls;

        return $argument->getType() === Greeter::class ? [new Greeter()] : [];
    }
}
