<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Http\Console;

use Middag\Framework\Http\Security\AccessRequirementReader;
use Middag\Framework\Http\Security\RouteAccessReport;
use Middag\Framework\Http\Security\RouteAccessRow;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Helper\Table;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Routing\RouteCollection;

/**
 * `middag:routes:access`: prints the access every route answers.
 *
 * - `--format=table|json` (default `table`). The JSON is stable, for a diff in CI.
 * - `--changed` lists only the routes whose access changes because an
 *   authenticator is bound: every route whose source is `default`.
 * - `--strict` makes the exit status 1 when that list is not empty, so a CI job
 *   can require an explicit `#[Auth]` or `#[Auth(login: false)]` on every route,
 *   and prints the routes that opted out of CSRF with `#[Csrf(disabled: true)]`.
 *
 * The `csrf` column is `checked`, `exempt`, or `none` when no CSRF step applies
 * (no authenticator and no session is bound).
 *
 * Registered only when `symfony/console` is installed.
 *
 * @internal
 */
#[AsCommand(name: 'middag:routes:access', description: 'List the access (public, login, login+capability) every route answers')]
final class RoutesAccessCommand extends Command
{
    public function __construct(
        private readonly RouteCollection $routes,
        private readonly AccessRequirementReader $reader,
        private readonly bool $authenticatorBound,
        private readonly bool $sessionBound = false,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('format', null, InputOption::VALUE_REQUIRED, 'Output format: table or json', 'table')
            ->addOption('changed', null, InputOption::VALUE_NONE, 'Only the routes whose access changes when an authenticator is bound (source "default")')
            ->addOption('strict', null, InputOption::VALUE_NONE, 'Exit with status 1 when a route depends on the default');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $format = $input->getOption('format');

        if (!in_array($format, ['table', 'json'], true)) {
            $output->writeln('<error>The format must be "table" or "json".</error>');

            return Command::INVALID;
        }

        $rows = RouteAccessReport::fromRoutes($this->routes, $this->reader, $this->authenticatorBound, $this->sessionBound);
        $all = $rows;
        $changed = array_values(array_filter($rows, static fn (RouteAccessRow $row): bool => $row->dependsOnTheDefault()));

        if (true === $input->getOption('changed')) {
            $rows = $changed;
        }

        if ('json' === $format) {
            $output->writeln(json_encode(
                ['routes' => array_map(static fn (RouteAccessRow $row): array => $row->toArray(), $rows)],
                JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR,
            ));
        } else {
            $this->table($output, $rows);
        }

        if (true === $input->getOption('strict')) {
            foreach ($all as $row) {
                if ($row->isCsrfExempt()) {
                    $output->writeln(sprintf('<comment>CSRF exempt: %s (%s) %s</comment>', $row->name, $row->path, $row->action), OutputInterface::VERBOSITY_QUIET);
                }
            }
        }

        if (true === $input->getOption('strict') && [] !== $changed) {
            $output->writeln(sprintf('<error>%d route(s) depend on the access default; declare #[Auth] or #[Auth(login: false)].</error>', count($changed)), OutputInterface::VERBOSITY_QUIET);

            return Command::FAILURE;
        }

        return Command::SUCCESS;
    }

    /**
     * @param list<RouteAccessRow> $rows
     */
    private function table(OutputInterface $output, array $rows): void
    {
        $table = new Table($output);
        $table->setHeaders(['Route', 'Path', 'Methods', 'Action', 'Access', 'Source', 'Capabilities', 'CSRF']);

        foreach ($rows as $row) {
            $table->addRow([
                $row->name,
                $row->path,
                [] === $row->methods ? 'ANY' : implode('|', $row->methods),
                $row->action,
                $row->access,
                $row->source,
                implode(', ', $row->capabilities),
                $row->csrf,
            ]);
        }

        $table->render();
    }
}
