<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Fixture\DiscoveryUnwirable\src;

/**
 * Discovery fixture: a scalar constructor argument without a default cannot
 * be autowired, so the compile fails until the class is excluded.
 *
 * @internal
 */
final readonly class MailerService
{
    public function __construct(public string $dsn) {}
}
