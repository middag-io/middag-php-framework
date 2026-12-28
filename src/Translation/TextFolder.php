<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Translation;

use PhpToken;
use Symfony\Component\Translation\Loader\JsonFileLoader;
use Symfony\Component\Translation\Loader\LoaderInterface;
use Symfony\Component\Translation\Loader\MoFileLoader;
use Symfony\Component\Translation\Loader\PhpFileLoader;
use Symfony\Component\Translation\Loader\PoFileLoader;
use Symfony\Component\Translation\Loader\XliffFileLoader;
use Symfony\Component\Translation\Loader\YamlFileLoader;

/**
 * Reads the texts of every language of a folder, in one of three shapes:
 *
 * - the one of Symfony: `<domain>.<locale>.<format>`, in `php`, `json`, `xlf`,
 *   `yaml`, `po` or `mo`;
 * - the one of WordPress: `<domain>.pot`, whose ids are the texts of the
 *   reference language, and `<domain>-<locale>.po` or `.mo`;
 * - the one of Moodle: `<locale>/<component>.php`, with `$string['key'] = '...';`.
 *
 * A file of Moodle is read and never run.
 *
 * @internal
 */
final readonly class TextFolder
{
    private const string SYMFONY = '/^(?<domain>.+)\.(?<locale>[a-z]{2,3}(?:[_@-][A-Za-z0-9]+)*)\.(?<format>php|json|xlf|xliff|yaml|yml|po|mo)$/D';

    private const string WORDPRESS = '/^(?<domain>.+)-(?<locale>[a-z]{2,3}(?:_[A-Za-z0-9]+)*)\.(?<format>po|mo)$/D';

    /** What gettext puts between the context of a text and its id. */
    private const string CONTEXT = "\x04";

    /**
     * @param array<string, array<string, array<string, string>>> $texts  by language, domain and key
     * @param bool                                                $printf whether a file is of gettext, whose values are the ones of `sprintf()`
     */
    private function __construct(
        public array $texts,
        public bool $printf,
    ) {}

    public static function read(string $folder, string $reference): self
    {
        $texts = [];
        $printf = false;

        foreach (self::entries($folder) as $file) {
            $path = $folder . '/' . $file;

            if (is_dir($path)) {
                if (preg_match('/^[a-z]{2,3}(?:_[a-z0-9]+)*$/D', $file) === 1) {
                    foreach (self::entries($path) as $component) {
                        $strings = str_ends_with($component, '.php') ? self::strings((string) file_get_contents($path . '/' . $component)) : [];

                        if ($strings !== []) {
                            $texts[$file][basename($component, '.php')] = $strings;
                        }
                    }
                }

                continue;
            }

            if (str_ends_with($file, '.pot')) {
                $domain = basename($file, '.pot');
                $ids = array_map(strval(...), array_keys(self::po($path)));
                $texts[$reference][$domain] = array_combine($ids, array_map(self::withNoContext(...), $ids));
                $printf = true;

                continue;
            }

            if (preg_match(self::SYMFONY, $file, $name) !== 1 && preg_match(self::WORDPRESS, $file, $name) !== 1) {
                continue;
            }

            // The binary file is made from the other one, which says more.
            if ($name['format'] === 'mo' && is_file(substr($path, 0, -2) . 'po')) {
                continue;
            }

            $locale = self::locale($name['locale']);
            $domain = str_ends_with($name['domain'], '+intl-icu') ? substr($name['domain'], 0, -strlen('+intl-icu')) : $name['domain'];
            $found = $name['format'] === 'po' ? self::po($path) : self::loader($name['format'])->load($path, $locale, $domain)->all($domain);

            if (in_array($name['format'], ['po', 'mo'], true)) {
                $printf = true;
                $found = array_map(self::whole(...), $found);
            }

            $texts[$locale][$domain] = $found + ($texts[$locale][$domain] ?? []);
        }

        ksort($texts);

        return new self($texts, $printf);
    }

    /** `pt-BR` and `pt_BR` are one language. */
    public static function locale(string $locale): string
    {
        return str_replace('-', '_', $locale);
    }

    /** The name of a text for a person to read: `Order (menu)` for the one of the context `menu`. */
    public static function name(string $key): string
    {
        [$context, $text] = array_pad(explode(self::CONTEXT, $key, 2), 2, null);

        return $text === null ? $key : sprintf('%s (%s)', $text, $context);
    }

    /**
     * @return list<string>
     */
    private static function entries(string $folder): array
    {
        $entries = is_dir($folder) ? scandir($folder) : [];

        return $entries === false ? [] : $entries;
    }

    private static function withNoContext(string $key): string
    {
        return str_contains($key, self::CONTEXT) ? explode(self::CONTEXT, $key, 2)[1] : $key;
    }

    /**
     * The texts of a `.po` or `.pot`. Symfony's reader forgets the context, and two
     * texts with the same id would be one, so it reads a copy where the context is in
     * the id, as in a `.mo`.
     *
     * @return array<array-key, string>
     */
    private static function po(string $path): array
    {
        $copy = (string) tempnam(sys_get_temp_dir(), 'mfw-po-');

        try {
            file_put_contents($copy, preg_replace_callback(
                '/^msgctxt\h+((?:"(?:[^"\\\]|\\\.)*"\s*)+)^msgid\h+"/m',
                static function (array $found): string {
                    // Each quoted part by itself: the end of one can be an escaped quote.
                    preg_match_all('/"((?:[^"\\\]|\\\.)*)"/', $found[1], $parts);

                    return 'msgid "' . implode('', $parts[1]) . self::CONTEXT;
                },
                (string) file_get_contents($path),
            ));

            return (new PoFileLoader())->load($copy, 'en')->all('messages');
        } finally {
            unlink($copy);
        }
    }

    /**
     * A plural with a form that nobody translated is not translated.
     */
    private static function whole(string $text): string
    {
        foreach (explode('|', $text) as $form) {
            // Symfony fills with a dash a form that the file does not have.
            if (in_array(trim($form), ['', '-'], true)) {
                return '';
            }
        }

        return $text;
    }

    /**
     * The texts of a language file of Moodle. Of a text that joins pieces, the
     * ones written in the file.
     *
     * @return array<string, string>
     */
    private static function strings(string $code): array
    {
        $tokens = array_values(array_filter(PhpToken::tokenize($code), static fn (PhpToken $token): bool => !$token->isIgnorable()));
        $strings = [];

        foreach ($tokens as $at => $token) {
            if ($token->text !== '$string' || ($tokens[$at + 1] ?? null)?->text !== '[' || !($tokens[$at + 2] ?? null)?->is(T_CONSTANT_ENCAPSED_STRING)
                || ($tokens[$at + 3] ?? null)?->text !== ']' || ($tokens[$at + 4] ?? null)?->text !== '=') {
                continue;
            }

            $text = '';

            for ($next = $at + 5; isset($tokens[$next]) && $tokens[$next]->text !== ';'; ++$next) {
                $text .= match (true) {
                    $tokens[$next]->is(T_CONSTANT_ENCAPSED_STRING) => self::literal($tokens[$next]->text),
                    $tokens[$next]->is(T_ENCAPSED_AND_WHITESPACE) => $tokens[$next]->text,
                    default => '',
                };
            }

            $strings[self::literal($tokens[$at + 2]->text)] = $text;
        }

        return $strings;
    }

    private static function literal(string $quoted): string
    {
        $text = substr($quoted, 1, -1);

        return $quoted[0] === '"' ? stripcslashes($text) : strtr($text, ['\\\\' => '\\', "\\'" => "'"]);
    }

    private static function loader(string $format): LoaderInterface
    {
        return match ($format) {
            'php' => new PhpFileLoader(),
            'json' => new JsonFileLoader(),
            'yaml', 'yml' => new YamlFileLoader(),
            'mo' => new MoFileLoader(),
            default => new XliffFileLoader(),
        };
    }
}
