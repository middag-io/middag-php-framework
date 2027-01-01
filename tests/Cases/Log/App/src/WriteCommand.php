<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Cases\Log\App\src;

use Middag\Framework\Logging\DebugSwitch;
use Middag\Framework\Observability\RequestId;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/** A command, and not a route: only in the environment `test` does the framework give a session on the command line. */
#[AsCommand('write')]
final class WriteCommand extends Command
{
    public function __construct(private readonly LoggerInterface $logger, private readonly RequestId $requestId, private readonly DebugSwitch $debug)
    {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $this->requestId->set(Line::$request);

        // Without debug, the default logger starts at `warning`.
        if (Line::$level === 'info') {
            $this->debug->turnOn(DebugSwitch::APP, 60);
        }

        Line::write($this->logger);

        return Command::SUCCESS;
    }
}
