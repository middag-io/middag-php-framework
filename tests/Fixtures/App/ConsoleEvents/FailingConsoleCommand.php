<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Fixtures\App\ConsoleEvents;

use RuntimeException;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * A command that throws, so the console dispatches `console.error`.
 *
 * @internal
 */
#[AsCommand(name: 'fixture:fail', description: 'Throws, to exercise console.error.')]
final class FailingConsoleCommand extends Command
{
    public const string NAME = 'fixture:fail';

    public const string MESSAGE = 'the fixture command failed';

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        throw new RuntimeException(self::MESSAGE);
    }
}
