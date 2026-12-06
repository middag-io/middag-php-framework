<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Fixtures\UnboundApp\Module\Context;

use Middag\Framework\Kernel\Module\AbstractModule;

/**
 * A module whose controller needs the HostComponentContextInterface port.
 *
 * @internal
 */
final class ContextModule extends AbstractModule
{
    protected const MODULE_IDNUMBER = 'context';
}
