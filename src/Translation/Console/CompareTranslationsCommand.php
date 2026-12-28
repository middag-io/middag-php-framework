<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Translation\Console;

use Middag\Framework\Translation\CatalogueComparison;
use Middag\Framework\Translation\TextFolder;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * `middag:translations:compare <folder>`: compares each language of a folder of
 * texts with the reference one, for a job that stops a publication.
 *
 * The folder has the shape of Symfony, of WordPress (`languages/`) or of Moodle
 * (`lang/`): see {@see TextFolder}. `vendor/bin/middag-compare-translations` runs it
 * alone, for a plugin that has no console. Every language that has a file in the folder has to
 * have every text of the reference, and none that the reference does not have.
 *
 * It ends with 0 when all of them are the same, with 1 when one is not, and
 * with 2 when the folder has no text of the reference language.
 *
 * @internal
 */
#[AsCommand(name: self::NAME, description: 'Compare the texts of each language with the ones of the reference language')]
final class CompareTranslationsCommand extends Command
{
    public const string NAME = 'middag:translations:compare';

    protected function configure(): void
    {
        $this
            ->addArgument('folder', InputArgument::REQUIRED, 'The folder with the texts: translations/, languages/ or lang/')
            ->addOption('reference', null, InputOption::VALUE_REQUIRED, 'The reference language', 'en')
            ->addOption('format', null, InputOption::VALUE_REQUIRED, 'Output format: text or json', 'text');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $folder = (string) $input->getArgument('folder');
        $reference = TextFolder::locale((string) $input->getOption('reference'));
        $format = $input->getOption('format');

        if (!in_array($format, ['text', 'json'], true)) {
            $output->writeln('<error>The format must be "text" or "json".</error>');

            return Command::INVALID;
        }

        $read = TextFolder::read($folder, $reference);
        $texts = $read->texts;

        if (!isset($texts[$reference])) {
            $output->writeln(sprintf('<error>The folder "%s" has no file of the reference language, "%s", such as messages.%2$s.php, my-plugin.pot or %2$s/local_plugin.php.</error>', OutputFormatter::escape($folder), OutputFormatter::escape($reference)));

            return Command::INVALID;
        }

        if (count($texts) === 1) {
            $output->writeln(sprintf('<error>The folder "%s" has no other language to compare with "%s". The name of a file says its language, such as messages.pt_BR.php, my-plugin-pt_BR.po or pt_br/local_plugin.php.</error>', OutputFormatter::escape($folder), OutputFormatter::escape($reference)));

            return Command::INVALID;
        }

        $different = [];

        foreach (array_diff_key($texts, [$reference => true]) as $locale => $domains) {
            foreach (array_keys($texts[$reference] + $domains) as $domain) {
                $comparison = CatalogueComparison::between($texts[$reference][$domain] ?? [], $domains[$domain] ?? [], $read->printf);

                if (!$comparison->isSame()) {
                    $different[] = ['language' => $locale, 'domain' => $domain, 'missing' => array_map(TextFolder::name(...), $comparison->missing), 'extra' => array_map(TextFolder::name(...), $comparison->extra), 'values' => array_map(TextFolder::name(...), $comparison->values)];
                }
            }
        }

        if ('json' === $format) {
            $output->writeln(json_encode(['reference' => $reference, 'languages' => array_keys($texts), 'different' => $different], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), OutputInterface::OUTPUT_RAW);
        } else {
            $this->tell($output, $different, count($texts) - 1, $reference);
        }

        return [] === $different ? Command::SUCCESS : Command::FAILURE;
    }

    /**
     * @param list<array{language: string, domain: string, missing: list<string>, extra: list<string>, values: list<string>}> $different
     */
    private function tell(OutputInterface $output, array $different, int $compared, string $reference): void
    {
        foreach ($different as $one) {
            foreach (['missing' => 'is missing', 'extra' => sprintf('is not in "%s"', $reference), 'values' => 'has other values'] as $what => $text) {
                foreach ($one[$what] as $key) {
                    $output->writeln(OutputFormatter::escape(sprintf('%s: %s "%s" %s', $one['language'], $one['domain'], $key, $text)));
                }
            }
        }

        $output->writeln(OutputFormatter::escape(
            [] === $different
                ? sprintf('%d language(s) compared with "%s": all the same.', $compared, $reference)
                : sprintf('The texts are not the same as the ones of "%s".', $reference),
        ));
    }
}
