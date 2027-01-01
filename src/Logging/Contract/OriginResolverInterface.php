<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Logging\Contract;

/**
 * Resolves the request origin for log lines.
 *
 * Adapters read host signals (CLI flags, the kind of the request, queue runner
 * context) and return a short tag. The network address of who asked is data of a
 * person, so no default returns it. When no origin can be determined, implementations
 * should return `'system'`.
 *
 * @api
 */
interface OriginResolverInterface
{
    /**
     * @return non-empty-string the way in, such as `web`, `rest`, `task`, `cron` or `cli`
     */
    public function resolve(): string;
}
