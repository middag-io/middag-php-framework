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

/**
 * A second message class, plain: it implements no contract and runs inline.
 *
 * @internal
 */
final readonly class OtherMessage
{
    public function __construct(public string $value = '') {}
}
