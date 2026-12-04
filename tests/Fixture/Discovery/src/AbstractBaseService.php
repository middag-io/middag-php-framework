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
 * Discovery fixture: abstract, so discovery never makes it a service.
 *
 * @internal
 */
abstract class AbstractBaseService
{
    abstract public function handle(): void;
}
