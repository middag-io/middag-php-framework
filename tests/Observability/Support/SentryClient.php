<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Observability\Support;

use Closure;
use Sentry\ClientInterface;
use Sentry\SentrySdk;
use Sentry\State\Hub;

/**
 * Puts a client in the place of the one of the process, in Sentry 4, which keeps
 * it in a hub, and in Sentry 5, which has none.
 *
 * @internal
 */
final class SentryClient
{
    private function __construct() {}

    /**
     * @param Closure(): void $work
     */
    public static function during(ClientInterface $client, Closure $work): void
    {
        if (!class_exists(Hub::class)) {
            // Not a plain call: the analysis reads Sentry 4, whose init() takes nothing.
            $init = [SentrySdk::class, 'init'];
            \call_user_func($init, $client);

            try {
                $work();
            } finally {
                \call_user_func($init, null);
            }

            return;
        }

        $before = SentrySdk::getCurrentHub();
        SentrySdk::setCurrentHub(new Hub($client));

        try {
            $work();
        } finally {
            SentrySdk::setCurrentHub($before);
        }
    }
}
