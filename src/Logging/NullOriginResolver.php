<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Logging;

use Middag\Framework\Http\FatalErrorHandler;
use Middag\Framework\Logging\Contract\OriginResolverInterface;

/**
 * Says by which way in the work of a line began, in an application with no host:
 *
 * - `web`, a page, and `rest`, a request that asks for data (JSON);
 * - `task`, a work of the queue, and `cron`, one that a schedule started;
 * - `cli`, a command.
 *
 * The network address of who asked is data of that person and is never in the
 * line. An application that needs it binds an {@see OriginResolverInterface} of
 * its own, and says for how long its log is kept.
 *
 * @api
 */
final readonly class NullOriginResolver implements OriginResolverInterface
{
    public function __construct(private ?WorkInHand $work = null) {}

    public function resolve(): string
    {
        // PHPUnit always runs under the cli SAPI (R-05).
        return $this->work->origin ?? (PHP_SAPI === 'cli' ? 'cli' : self::ofServer($_SERVER));
    }

    /**
     * @param array<array-key, mixed> $server
     *
     * @return non-empty-string
     *
     * @internal
     */
    public static function ofServer(array $server): string
    {
        return FatalErrorHandler::serverWantsJson($server) ? 'rest' : 'web';
    }
}
