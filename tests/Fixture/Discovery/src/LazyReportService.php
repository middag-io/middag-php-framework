<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Fixture\Discovery\src;

use Symfony\Component\DependencyInjection\Attribute\Lazy;

/**
 * Discovery fixture: marked with Symfony's #[Lazy], so its definition is lazy
 * once the container compiles.
 *
 * @internal
 */
#[Lazy]
class LazyReportService
{
    public function run(): string
    {
        return 'report';
    }
}
