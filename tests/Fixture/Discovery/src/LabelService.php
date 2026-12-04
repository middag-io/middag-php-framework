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

/**
 * Discovery fixture: `config/services.php` sets its argument, which wins
 * over the discovered default.
 *
 * @internal
 */
final readonly class LabelService
{
    public function __construct(public string $label = 'discovered') {}
}
