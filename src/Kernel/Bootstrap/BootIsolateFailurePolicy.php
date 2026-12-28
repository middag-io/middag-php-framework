<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Kernel\Bootstrap;

use Middag\Framework\Http\FatalErrorHandler;
use Middag\Framework\Kernel\Contract\BootFailurePolicyInterface;
use Middag\Framework\Kernel\Contract\ModuleInterface;
use Middag\Framework\Logging\FailSafeLogger;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Throwable;

/**
 * The policy that says whose the module that failed is, in one `critical` line,
 * and isolates the one that somebody else wrote: the start goes on without it.
 * A module of the application stops the start, as with
 * {@see BootRethrowFailurePolicy}, so a defect of ours is seen at the
 * publication.
 *
 * The code that loads the modules knows whose each one is, by the place where
 * it found it, and says so with `$thirdParty`. A module that is not in the list
 * is of the application, so with no list every failure stops the start. A
 * product that prefers to stay up also without a module of its own passes
 * `isolateOurs: true`: then every failure is isolated.
 *
 * Pair it with {@see FatalErrorHandler} to also catch fatals raised outside the
 * start of the modules.
 *
 * @api
 */
final readonly class BootIsolateFailurePolicy implements BootFailurePolicyInterface
{
    /**
     * @param list<class-string<ModuleInterface>> $thirdParty  the modules that somebody else wrote, by class
     * @param bool                                $isolateOurs isolate a module of the application too
     */
    public function __construct(
        private LoggerInterface $logger = new NullLogger(),
        private array $thirdParty = [],
        private bool $isolateOurs = false,
    ) {}

    public function handle(ModuleInterface $module, Throwable $e): void
    {
        $ours = !\in_array($module::class, $this->thirdParty, true);
        $stops = $ours && !$this->isolateOurs;

        (new FailSafeLogger($this->logger))->critical(
            $stops
                ? '[boot] Module "{module}" ({owner}) failed to boot and stopped the start: {message}'
                : '[boot] Module "{module}" ({owner}) failed to boot and was isolated: {message}',
            [
                'module' => $module->getName(),
                'owner' => $ours ? 'application' : 'third party',
                'message' => $e->getMessage(),
                'exception' => $e,
            ],
        );

        if ($stops) {
            throw $e;
        }
    }
}
