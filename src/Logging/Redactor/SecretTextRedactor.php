<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Logging\Redactor;

use Middag\Framework\Logging\Contract\SecretRedactorInterface;
use Middag\Framework\Logging\LogTrace;
use UnexpectedValueException;

/**
 * Removes the secrets it can recognise from a free text, such as an exception
 * message or a field of a log: the credentials of a URL, of an authorization or
 * a cookie header, a JSON Web Token, the prefixed keys of common providers, and
 * the value of each `key=value`, `key: value` or `"key":"value"` pair whose key
 * the {@see SecretRedactorInterface} takes for a secret, a word with letters and
 * digits after `key` or `token`, and what follows the `?` of an address. What a
 * pattern added to {@see DefaultSecretRedactor} matches is removed too.
 *
 * A secret with no known shape and no key beside it cannot be told from any
 * other word, so this text belongs in a log and never in a row or on a screen.
 *
 * @internal
 */
final readonly class SecretTextRedactor
{
    /**
     * The text that is read, in bytes. The patterns are not linear on every
     * input, and a failing message must not cost the process its memory.
     */
    private const int MAX_LENGTH = 32_768;

    /** Text whose shape alone says that its group `secret` is one. */
    private const array SHAPES = [
        // The `user:password@` of a URL or a DSN.
        '#://(?<secret>[^\s/?\#"\'<>]+)@#',
        // A scheme with several parameters takes the rest of the line; any other, one word.
        '#\b(?:Proxy-)?Authorization["\'\\\]*\h*[:=]\h*["\'\\\]*(?!\{)(?<secret>(?:Digest|OAuth|Hawk|AWS4-HMAC-SHA256)\h[^\r\n]+|(?:[a-z][\w-]*\h+)?[^\s"\'\\\]+)#i',
        // The pairs of a cookie header, up to the last one.
        '#\b(?:Set-)?Cookie["\'\\\]*\h*[:=]\h*["\'\\\]*(?<secret>(?:[^\s=;,{"\'\\\]+=(?:"[^"\r\n]*(?:"|\z)|[^\s;"\'\\\]*)(?:;\h*)?)+)#i',
        // An uppercase letter or a digit past the first character, or the length, tells a credential from a word.
        '#\b(?i:Bearer|Basic)\s+(?<secret>(?=[\w.~+/=-]+[A-Z0-9])[\w.~+/=-]{6,}|[\w.~+/=-]{24,})#',
        // A JSON Web Token, signed or encrypted, and the prefixed keys of common providers.
        '#\b(?<secret>eyJ[\w-]+(?:\.[\w-]*)+)#',
        '#\b(?<secret>(?:[spr]k_(?:live|test)_|gh[pousr]_|github_pat_|xox[abeprs]-|AKIA|ASIA)[\w-]{8,})#',
        // `key k-111 refused`: letters and digits tell it from a word and from a number. The key of a table, of a list or of a call is a name.
        '#(?<!(?i:idempotency)[ -]|sort |foreign |primary |unique |for |array |cache |unexpected )\b(?i:key|token)\b["\']?\h*[:=]?\h*["\']?(?<secret>(?=[\w~+/=-]*\d)(?=[\w~+/=-]*[A-Za-z])[\w~+/=-]{5,})#',
        // What follows the `?` of an address.
        '#\b[A-Za-z][A-Za-z0-9+.-]{0,20}://[^\s?"\'<>]*+\?(?<secret>[^\s"\'<>\#]++(?:[^\r\n"\'<>\#]*&[\w.\[\]%-]+=[^\s"\'<>\#]*)?)#',
        // The same between quotes, where a space is of the address too.
        '#(?<=["\'])[A-Za-z][A-Za-z0-9+.-]{0,20}://[^\s?"\'<>]*+\?(?<secret>[^\r\n"\'<>\#]++)(?=[\#"\'])#',
    ];

    /** What identifies a person by its shape alone: an e-mail address, and a phone that starts with `+`. The name of a file (`logo@2x.png`) and an address of git are none. */
    private const array PERSONAL = [
        '#(?<![\w.%+-])(?!git@[\w.-]+:)(?<secret>[^\s@/:;,<>()"\'\\\\\[\]]{1,64}@(?!\dx\.(?:png|jpe?g|gif|webp|avif|svg)\b)(?:[\w\x80-\xff-]{1,63}\.)+[A-Za-z\x80-\xff][\w\x80-\xff-]+)#',
        '#(?<![\w+])(?<secret>\+\d(?:[\h().-]?[\h().-]?\d){7,14})(?!\d)#',
    ];

    /** A pair of a JSON text that is itself inside a JSON string. */
    private const string ESCAPED_PAIR = '/\\\+"(?<key>[\w.-]+(?:\[[\w.-]*\])*)\\\+"\s*:\s*\\\+"(?<value>[^"\\\]*)/';

    /** A key and its `=`, `:` or `=>`. The place of a line (`Auth.php:42`) and a call (`Auth::run()`) are not pairs. */
    private const string KEY = '/(?<![\w\\\.-])(["\']?[A-Za-z_][\w.-]*+(?:\[[\h"\'\\\]*+[\w.-]*+[\h"\'\\\]*+\])*+["\']?)(?!(?<=\.php):\d+\b|::\w+\()\s*+(?:=>|[=:])\s*+/';

    /** A run of an address, up to the next parameter, that has something percent-encoded. */
    private const string ENCODED = '/(?<run>[^\s"\'<>&;,]*%[0-9A-Fa-f]{2}[^\s"\'<>&;,]*+)/';

    /** A quote that never closes takes the rest: the text can be cut inside it. */
    private const string VALUE = '/\G(?:\\\++(?<quote>["\'])(?:(?!\\\++\k<quote>)[^\r\n])*+(?:\\\++\k<quote>)?|"(?:[^"\\\]++|\\\.)*+(?:"|\\\?\z)|\'(?:[^\'\\\]++|\\\.)*+(?:\'|\\\?\z)|[^\s,;&"\'<>(){}\[\]]+)/s';

    /** A number written in groups, such as a phone or a card: the value of a pair ends at the first space, and the rest is part of it. */
    private const string NUMBER = '/\G\+?\(?\d(?:[\h().-]*\d)*/';

    public function __construct(private SecretRedactorInterface $redactor) {}

    /**
     * The message of a line. When it is a fixed name, it says nothing of anybody.
     * Any other one can carry a value, and an e-mail address or a phone in it is
     * hidden too. Inside a field, only the name of the field says that.
     */
    public function redactMessage(string $message): string
    {
        return $this->read($message, LogTrace::isEvent($message) ? [] : self::PERSONAL);
    }

    public function redact(string $text): string
    {
        return $this->read($text);
    }

    /**
     * @param list<string> $more shapes besides the ones of a secret
     */
    private function read(string $text, array $more = []): string
    {
        $cut = strlen($text) > self::MAX_LENGTH;

        try {
            $text = $cut ? $this->cut($text) : $text;

            // Every secret is looked for in the text as it came: one replaced
            // first would hide the key or the shape of the next.
            $ranges = [...$this->shapes($text, self::SHAPES), ...$this->additions($text), ...$this->escapedPairs($text), ...$this->pairs($text), ...$this->encoded($text, $more)];

            // A password before the `@` of an address looks like the name of an e-mail, and the address stays.
            foreach ($this->shapes($text, $more) as $found) {
                if (array_filter($ranges, static fn (array $range): bool => $range[0] <= $found[0] && $found[0] < $range[1]) === []) {
                    $ranges[] = $found;
                }
            }
        } catch (UnexpectedValueException) {
            // A text the engine cannot read is not shown unread.
            return DefaultSecretRedactor::REDACTED;
        }

        return $this->replace($text, $ranges) . ($cut ? '[cut]' : '');
    }

    /**
     * Cuts at the last space or, in a text with none near, at the last
     * delimiter: half a secret has no shape.
     */
    private function cut(string $text): string
    {
        $text = substr($text, 0, self::MAX_LENGTH);
        $tail = substr($text, -1024);

        foreach (['/\s\S*+\z/', '/[,&;][^,&;]*+\z/'] as $end) {
            $match = $this->match($end, $tail);

            if ($match !== null) {
                $kept = substr($text, 0, self::MAX_LENGTH - strlen($tail) + $match[0][1] + 1);

                // A URL whose credentials the cut may have parted from their `@`.
                $url = $this->match('#://[^\s/?\#"\'<>]*+\z#', $kept);

                return $url === null ? $kept : substr($kept, 0, $url[0][1] + 3);
            }
        }

        return '';
    }

    /**
     * @param list<string> $shapes
     *
     * @return list<array{int, int, string}> offset, end, replacement
     */
    private function shapes(string $text, array $shapes): array
    {
        $ranges = [];

        foreach ($shapes as $shape) {
            for ($offset = 0; ($match = $this->match($shape, $text, $offset)) !== null;) {
                [$secret, $start] = $match['secret'];
                $offset = $start + strlen($secret);
                $ranges[] = [$start, $offset, DefaultSecretRedactor::REDACTED];
            }
        }

        return $ranges;
    }

    /**
     * What the patterns of the project match.
     *
     * @return list<array{int, int, string}> offset, end, replacement
     *
     * @throws UnexpectedValueException when the engine gives up on the text
     */
    private function additions(string $text): array
    {
        $ranges = [];

        foreach ($this->redactor instanceof DefaultSecretRedactor ? $this->redactor->additionalPatterns() : [] as $pattern) {
            if (preg_match_all($pattern, $text, $matches, PREG_OFFSET_CAPTURE) === false) {
                throw new UnexpectedValueException(preg_last_error_msg());
            }

            foreach ($matches[0] as [$found, $start]) {
                if ($found !== '') {
                    $ranges[] = [$start, $start + strlen($found), DefaultSecretRedactor::REDACTED];
                }
            }
        }

        return $ranges;
    }

    /**
     * @return list<array{int, int, string}> offset, end, replacement
     */
    private function escapedPairs(string $text): array
    {
        $ranges = [];

        for ($offset = 0; ($match = $this->match(self::ESCAPED_PAIR, $text, $offset)) !== null;) {
            [$value, $start] = $match['value'];
            $offset = $start + strlen($value);
            $replacement = $this->redactValue($match['key'][0], $value);

            if ($replacement !== $value) {
                $ranges[] = [$start, $offset, $replacement];
            }
        }

        return $ranges;
    }

    /**
     * One pair at a time, so the values are never all in memory. The search
     * goes on inside each value, because it can hold the key of the next pair
     * (`failed: password=x`).
     *
     * @return list<array{int, int, string}> offset, end, replacement
     */
    private function pairs(string $text): array
    {
        $ranges = [];

        for ($offset = 0; ($match = $this->match(self::KEY, $text, $offset)) !== null;) {
            $offset = $match[0][1] + strlen($match[0][0]);

            $number = $this->match(self::NUMBER, $text, $offset)[0][0] ?? '';
            $value = $this->match(self::VALUE, $text, $offset)[0][0] ?? ($number === '' ? null : $number);

            if ($value === null || $this->isProse($match[0][0], $match[1][0], $value)) {
                continue;
            }

            $start = $offset;

            // The quotes stay, so a JSON text is still one.
            if (strlen($value) > 1 && in_array($value[0], ['"', "'"], true) && $value[-1] === $value[0]) {
                $value = substr($value, 1, -1);
                ++$start;
            }

            $replacement = $this->redactValue(trim($match[1][0], '"\''), $value);

            if ($replacement !== $value) {
                $ranges[] = [$start, $start + max(strlen($value), strlen($number)), $replacement];
            }
        }

        return $ranges;
    }

    /**
     * `Session: morning` and `Sign: Ana` are common in a sentence: the bare word,
     * a colon and a short word of letters only. Any other form is a pair. Only the
     * default redactor has this exception, and not for a key the project adds,
     * which it also finds inside a longer name.
     */
    private function isProse(string $pair, string $key, string $value): bool
    {
        return $this->redactor instanceof DefaultSecretRedactor
            && in_array(strtolower($key), ['session', 'sign'], true)
            && str_ends_with(rtrim($pair), ':')
            && preg_match('/^\p{L}{1,20}[.!?]?$/Du', $value) === 1
            && $this->redactor->redact([$key . '_count' => 'x']) === [$key . '_count' => 'x'];
    }

    /**
     * What is percent-encoded is read decoded, as who receives it reads it: an
     * address inside a parameter, or the name of a nested one. Nothing decoded
     * reaches the log: the value of the run is hidden whole.
     *
     * @param list<string> $more
     *
     * @return list<array{int, int, string}> offset, end, replacement
     */
    private function encoded(string $text, array $more): array
    {
        $ranges = [];

        for ($offset = 0; ($match = $this->match(self::ENCODED, $text, $offset)) !== null;) {
            [$run, $start] = $match['run'];
            $offset = $start + strlen($run);
            // What follows the `?` of an address is hidden already, and the address stays.
            $run = $this->match('#^[A-Za-z][A-Za-z0-9+.-]{0,20}://[^?]*+(?=\?)#', $run)[0][0] ?? $run;
            $decoded = rawurldecode($run);

            if ($this->read($decoded, $more) === $decoded) {
                continue;
            }

            // The name of the parameter stays, when it says nothing by itself.
            $name = strstr($run, '=', true);
            $kept = $name === false || $this->read(rawurldecode($name), $more) !== rawurldecode($name) ? 0 : strlen($name) + 1;
            $ranges[] = [$start + $kept, $start + strlen($run), DefaultSecretRedactor::REDACTED];
        }

        return $ranges;
    }

    /**
     * Ranges that overlap become one, under the replacement of the first.
     *
     * @param list<array{int, int, string}> $ranges offset, end, replacement
     */
    private function replace(string $text, array $ranges): string
    {
        usort($ranges, static fn (array $a, array $b): int => $a[0] <=> $b[0] ?: $b[1] <=> $a[1]);

        $redacted = '';
        $done = 0;

        foreach ($ranges as [$start, $end, $replacement]) {
            if ($start >= $done) {
                $redacted .= substr($text, $done, $start - $done) . $replacement;
            }

            $done = max($done, $end);
        }

        return $redacted . substr($text, $done);
    }

    /**
     * The groups of the first match, each with its offset, or null.
     *
     * @return null|array<array-key, array{string, int}>
     *
     * @throws UnexpectedValueException when the engine gives up on the text
     */
    private function match(string $pattern, string $text, int $offset = 0): ?array
    {
        $found = preg_match($pattern, $text, $match, PREG_OFFSET_CAPTURE, $offset);

        if ($found === false) {
            throw new UnexpectedValueException(preg_last_error_msg());
        }

        return $found === 1 ? $match : null;
    }

    /** `X-Api-Key` is asked for as `X_Api_Key` too: a header name has no underscore. */
    private function redactValue(string $key, string $value): string
    {
        // The word is common in a sentence (`Invalid cookie: consent missing`), and the header has its own shape.
        if (in_array(strtolower($key), ['cookie', 'set-cookie'], true)) {
            return $value;
        }

        foreach (array_unique([$key, str_replace('-', '_', $key)]) as $name) {
            $redacted = $this->redactor->redact([$name => $value])[$name] ?? $value;

            if ($redacted !== $value) {
                return is_scalar($redacted) ? (string) $redacted : DefaultSecretRedactor::REDACTED;
            }
        }

        return $value;
    }
}
