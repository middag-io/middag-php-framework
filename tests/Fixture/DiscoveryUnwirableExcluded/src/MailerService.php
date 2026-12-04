<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Fixture\DiscoveryUnwirableExcluded\src;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

/**
 * Discovery fixture: a scalar constructor argument without a default cannot
 * be autowired; `#[Exclude]` keeps it out of the container.
 *
 * @internal
 */
#[Exclude]
final readonly class MailerService
{
    public function __construct(public string $dsn) {}
}
