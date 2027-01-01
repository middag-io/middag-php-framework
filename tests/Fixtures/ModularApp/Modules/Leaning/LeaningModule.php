<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Fixtures\ModularApp\Modules\Leaning;

use Middag\Framework\Kernel\Module\AbstractModule;

/**
 * A module that needs the one that fails.
 *
 * @internal
 */
final class LeaningModule extends AbstractModule
{
    protected const MODULE_IDNUMBER = 'leaning';

    protected const REQUIRES = ['fragile'];

    public static int $boots = 0;

    public function boot(): void
    {
        ++self::$boots;
    }
}
