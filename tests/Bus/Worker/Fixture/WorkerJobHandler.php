<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Bus\Worker\Fixture;

use RuntimeException;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\Exception\UnrecoverableMessageHandlingException;

/**
 * Value `fail` throws a plain exception, `unrecoverable` an unrecoverable one,
 * anything else is recorded in {@see self::$attempts}.
 *
 * @internal
 */
#[AsMessageHandler]
final class WorkerJobHandler
{
    /** @var list<string> */
    public static array $attempts = [];

    public function __invoke(WorkerJob $job): void
    {
        self::$attempts[] = $job->value;

        if ($job->value === 'fail') {
            throw new RuntimeException('handler down');
        }

        if ($job->value === 'unrecoverable') {
            throw new UnrecoverableMessageHandlingException('never retry');
        }
    }
}
