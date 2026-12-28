<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Fixtures\ModularApp\Modules\Fragile;

use Middag\Framework\Kernel\Module\AbstractModule;
use Psr\Container\ContainerInterface;
use RuntimeException;

/**
 * A module that fails in the step a test names.
 *
 * @internal
 */
final class FragileModule extends AbstractModule
{
    protected const MODULE_IDNUMBER = 'fragile';

    public static string $failsIn = '';

    public function register(ContainerInterface $container): void
    {
        if ('register' === self::$failsIn) {
            throw new RuntimeException('It broke in register.');
        }

        parent::register($container);
    }

    public function boot(): void
    {
        if ('boot' === self::$failsIn) {
            throw new RuntimeException('It broke in boot.');
        }

        parent::boot();
    }
}
