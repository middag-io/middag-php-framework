<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Bus\Fixture;

use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Middleware\MiddlewareInterface;
use Symfony\Component\Messenger\Middleware\StackInterface;

/**
 * A middleware an adapter would add: it records that it ran.
 *
 * @internal
 */
final class ProbeMiddleware implements MiddlewareInterface
{
    public static int $runs = 0;

    public function handle(Envelope $envelope, StackInterface $stack): Envelope
    {
        ++self::$runs;

        return $stack->next()->handle($envelope, $stack);
    }
}
