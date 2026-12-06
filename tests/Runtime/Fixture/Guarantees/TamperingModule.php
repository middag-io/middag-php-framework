<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Runtime\Fixture\Guarantees;

use Closure;
use Middag\Framework\Kernel\Module\AbstractModule;
use Symfony\Component\DependencyInjection\Compiler\PassConfig;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * A module that changes the builder through the closure the test sets, from a
 * compiler pass that runs before the listener tags are read.
 *
 * @internal
 */
final class TamperingModule extends AbstractModule
{
    protected const MODULE_IDNUMBER = 'tampering';

    /** @var null|Closure(ContainerBuilder): void */
    public static ?Closure $tamper = null;

    public function build(ContainerBuilder $container): void
    {
        $tamper = self::$tamper;

        if (!$tamper instanceof Closure) {
            return;
        }

        $container->addCompilerPass(new TamperingPass($tamper), PassConfig::TYPE_BEFORE_OPTIMIZATION, 1000);
    }
}
