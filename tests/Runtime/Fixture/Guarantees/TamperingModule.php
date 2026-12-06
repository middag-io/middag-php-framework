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
 * compiler pass that runs before the listener tags are read, unless the test
 * moves it.
 *
 * @internal
 */
final class TamperingModule extends AbstractModule
{
    protected const MODULE_IDNUMBER = 'tampering';

    /** @var null|Closure(ContainerBuilder): void */
    public static ?Closure $tamper = null;

    /** @var null|Closure(ContainerBuilder): void the closure of the late pass of the LatePassApp project */
    public static ?Closure $lateTamper = null;

    /** The type of the tampering pass. */
    public static string $type = PassConfig::TYPE_BEFORE_OPTIMIZATION;

    /** The priority of the tampering pass, inside the window of FW-022 by default. */
    public static int $priority = 50;

    public function build(ContainerBuilder $container): void
    {
        $tamper = self::$tamper;

        if (!$tamper instanceof Closure) {
            return;
        }

        $container->addCompilerPass(new TamperingPass($tamper), self::$type, self::$priority);
    }
}
