<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Conformance\Fixture;

use LogicException;
use Middag\Framework\Kernel\Contract\LoaderFailurePolicyInterface;
use Throwable;

/**
 * A policy that isolates and skips correctly, and propagates by wrapping the
 * failure in a throwable of its own that **carries it as its cause**, naming
 * the artifact in the message — what a host policy does to say which module
 * and which artifact failed.
 *
 * The conformance kit accepts this: the cause is still reachable. `$levels`
 * wraps more than once, so the kit's walk of the `getPrevious()` chain is
 * exercised beyond one level.
 *
 * @internal
 */
final readonly class WrappingLoaderFailurePolicy implements LoaderFailurePolicyInterface
{
    public function __construct(private SlugLoaderFailurePolicy $inner) {}

    public function shouldSkipClass(string $class): bool
    {
        return $this->inner->shouldSkipClass($class);
    }

    public function isolateOrThrow(string $artifact, string $class, Throwable $throwable): bool
    {
        try {
            return $this->inner->isolateOrThrow($artifact, $class, $throwable);
        } catch (Throwable $propagated) {
            throw new LogicException('loader failure in ' . $artifact . ': ' . $propagated->getMessage(), $propagated->getCode(), $propagated);
        }
    }
}
