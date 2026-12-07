<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Runtime\Internal;

use Symfony\Component\Cache\PruneableInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * `middag:rate-limiter:prune`: deletes the expired entries of the rate limiter
 * pool. A filesystem pool deletes an expired entry only when it reads it, so
 * an application schedules this command.
 *
 * @internal
 */
#[AsCommand(name: self::NAME, description: 'Delete the expired entries of the rate limiter pool')]
final class RateLimiterPruneCommand extends Command
{
    public const string NAME = 'middag:rate-limiter:prune';

    public function __construct(
        private readonly PruneableInterface $pool,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        if (!$this->pool->prune()) {
            $output->writeln('<error>The rate limiter pool could not be pruned.</error>');

            return Command::FAILURE;
        }

        $output->writeln('The expired entries of the rate limiter pool were deleted.');

        return Command::SUCCESS;
    }
}
