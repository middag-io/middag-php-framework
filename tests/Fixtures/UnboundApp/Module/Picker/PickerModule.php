<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Fixtures\UnboundApp\Module\Picker;

use Middag\Framework\Kernel\Module\AbstractModule;

/**
 * A module whose controller needs the EntitySourceRegistry port.
 *
 * @internal
 */
final class PickerModule extends AbstractModule
{
    protected const MODULE_IDNUMBER = 'picker';
}
