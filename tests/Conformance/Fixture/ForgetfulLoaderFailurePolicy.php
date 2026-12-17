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
 * A policy that isolates and skips correctly, but propagates by throwing a
 * throwable that **drops the failure it was given**: no `previous`, only the
 * message copied over.
 *
 * It exists to prove that the conformance kit refuses exactly that. Every
 * other clause of the kit holds here, so a failure of the kit against it names
 * the propagation clause and nothing else.
 *
 * Note where the `throw` sits, and why: see the comment in the method.
 *
 * @internal
 */
final readonly class ForgetfulLoaderFailurePolicy implements LoaderFailurePolicyInterface
{
    public function __construct(private SlugLoaderFailurePolicy $inner) {}

    public function shouldSkipClass(string $class): bool
    {
        return $this->inner->shouldSkipClass($class);
    }

    public function isolateOrThrow(string $artifact, string $class, Throwable $throwable): bool
    {
        $message = null;

        try {
            return $this->inner->isolateOrThrow($artifact, $class, $throwable);
        } catch (Throwable $propagated) {
            $message = $propagated->getMessage();
        }

        // Thrown outside the catch on purpose: `ThrowWithPreviousExceptionRector`
        // of `composer check:rector` chains a throw written inside one, which
        // is the right default everywhere but here, where losing the cause is
        // the whole point of the fixture.
        throw new LogicException('loader failure in ' . $artifact . ': ' . $message);
    }
}
