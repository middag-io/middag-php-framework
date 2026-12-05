<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Fixture\PrivateDefaults\src\Dto;

/**
 * A message with no handler injected anywhere.
 *
 * @internal
 */
final readonly class Ping
{
    public function __construct(
        public string $payload,
    ) {}
}
