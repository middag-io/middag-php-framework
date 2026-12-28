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
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Translation\Loader\JsonFileLoader;
use Symfony\Component\Translation\Loader\LoaderInterface;
use Symfony\Component\Translation\Loader\PhpFileLoader;
use Symfony\Component\Translation\Loader\XliffFileLoader;
use Symfony\Component\Translation\Loader\YamlFileLoader;

/**
 * `middag:translations:compare <folder>`: compares each language of a folder of
 * texts with the reference one, for a job that stops a publication.
 *
 * The files have the names of Symfony, `<domain>.<locale>.<format>`, in `php`,
 * `json`, `xlf` or `yaml`. Every language that has a file in the folder has to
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

    private const string FILE = '/^(?<domain>.+)\.(?<locale>[A-Za-z0-9@_-]+)\.(?<format>php|json|xlf|xliff|yaml|yml)$/D';

    protected function configure(): void
    {
        $this
            ->addArgument('folder', InputArgument::REQUIRED, 'The folder with the files <domain>.<locale>.<format>')
            ->addOption('reference', null, InputOption::VALUE_REQUIRED, 'The reference language', 'en')
            ->addOption('format', null, InputOption::VALUE_REQUIRED, 'Output format: text or json', 'text');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $folder = (string) $input->getArgument('folder');
        $reference = self::locale((string) $input->getOption('reference'));
        $format = $input->getOption('format');

        if (!in_array($format, ['text', 'json'], true)) {
            $output->writeln('<error>The format must be "text" or "json".</error>');

            return Command::INVALID;
        }

        $texts = self::texts($folder);

        if (!isset($texts[$reference])) {
            $output->writeln(sprintf('<error>The folder "%s" has no file of the reference language, "%s", such as messages.%2$s.php.</error>', OutputFormatter::escape($folder), OutputFormatter::escape($reference)));

            return Command::INVALID;
        }

        $different = [];

        foreach (array_diff_key($texts, [$reference => true]) as $locale => $domains) {
            foreach (array_keys($texts[$reference] + $domains) as $domain) {
                $comparison = CatalogueComparison::between($texts[$reference][$domain] ?? [], $domains[$domain] ?? []);

                if (!$comparison->isSame()) {
                    $different[] = ['language' => $locale, 'domain' => $domain, 'missing' => $comparison->missing, 'extra' => $comparison->extra, 'values' => $comparison->values];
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

    /**
     * @return array<string, array<string, array<string, string>>> by language, domain and key
     */
    private static function texts(string $folder): array
    {
        $texts = [];
        $files = is_dir($folder) ? scandir($folder) : [];

        foreach (false === $files ? [] : $files as $file) {
            if (1 !== preg_match(self::FILE, $file, $name)) {
                continue;
            }

            $locale = self::locale($name['locale']);
            $domain = str_ends_with($name['domain'], '+intl-icu') ? substr($name['domain'], 0, -strlen('+intl-icu')) : $name['domain'];
            $catalogue = self::loader($name['format'])->load($folder . '/' . $file, $locale, $domain);
            $texts[$locale][$domain] = $catalogue->all($domain) + ($texts[$locale][$domain] ?? []);
        }

        ksort($texts);

        return $texts;
    }

    private static function loader(string $format): LoaderInterface
    {
        return match ($format) {
            'php' => new PhpFileLoader(),
            'json' => new JsonFileLoader(),
            'yaml', 'yml' => new YamlFileLoader(),
            default => new XliffFileLoader(),
        };
    }

    /** `pt-BR` and `pt_BR` are one language. */
    private static function locale(string $locale): string
    {
        return str_replace('-', '_', $locale);
    }
}
