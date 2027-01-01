<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Fixtures\PersonalDataApp\Modules\Off;

use Middag\Framework\Kernel\Module\AbstractModule;

/**
 * @internal
 */
final class OffModule extends AbstractModule
{
    protected const MODULE_IDNUMBER = 'off';

    public function isEnabled(): bool
    {
        return false;
    }
}
