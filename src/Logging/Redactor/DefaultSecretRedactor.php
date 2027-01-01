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

use InvalidArgumentException;
use Middag\Framework\Logging\Contract\SecretRedactorInterface;

/**
 * Default secret redactor: replaces values of well-known sensitive keys with a
 * fixed placeholder, recursing into nested arrays.
 *
 * Key matching is case-insensitive and substring-based, so `user_password`,
 * `API_KEY` and `authorizationHeader` all match. A key fragment of two words
 * matches with any separator or none: `private_key` also finds `privateKey`,
 * `PRIVATE-KEY` and `private key`. A short key that is part of common words is
 * matched as a whole word: `sig` and `urlSig`, and not `design`; `session` and
 * `sign` only as the last word, so `session_count` stays readable. A few common
 * names that hold a sensitive fragment and no secret stay readable too: `author`,
 * `authenticated`, `token_type` and the number of `max_tokens`.
 *
 * The e-mail and the phone of a person are hidden by the name of the field too
 * (`email`, `e-mail`, `userEmail`, `phone_number`, `telefone`, `celular`,
 * `whatsapp`; `mobile`, `tel`, `cel`, `fone` and `fax` as the last word), whatever
 * the value, so `email_sent` is hidden as well: give a harmless field another name.
 * A name in another language, or one that does not say what it holds (`contact`),
 * is not known: say it in `$additionalKeys`.
 *
 * The built-in key list covers the common credentials and these two; it knows
 * no country, so it names no national document. A project that logs one says
 * its name in `$additionalKeys`, and in `$additionalPatterns` how its number is
 * written, to hide it inside any text. Bind a different
 * {@see SecretRedactorInterface} to replace the strategy entirely.
 *
 * @api
 */
final readonly class DefaultSecretRedactor implements SecretRedactorInterface
{
    public const string REDACTED = '[REDACTED]';

    /**
     * Built-in sensitive key fragments (lower-case, matched as substrings).
     *
     * @var list<string>
     */
    private const array DEFAULT_KEYS = [
        'password',
        'passwd',
        'pwd',
        'secret',
        'token',
        'api_key',
        'authorization',
        'auth',
        'credential',
        'cookie',
        'private_key',
        'session_id',
        'session_key',
        'sesskey',
        'phpsessid',
        'moodlesession',
        'signature',
        'card_number',
        'cvv',
        'cvc',
        'ssn',
        'email',
        'phone',
        'telefon',
        'celular',
        'whatsapp',
        'msisdn',
        'mobile_number',
    ];

    /**
     * Built-in sensitive words (lower-case), too short to be matched inside another.
     *
     * @var list<string>
     */
    private const array DEFAULT_WORDS = ['sig', 'sid', 'hmac'];

    /**
     * Built-in sensitive words (lower-case) that say so only at the end of a key.
     *
     * @var list<string>
     */
    private const array DEFAULT_LAST_WORDS = ['session', 'sign', 'mobile', 'movil', 'tel', 'cel', 'fone', 'fax'];

    /** `e-mail` and `e_mail`. The two words joined would also be in `template_mail`. */
    private const string E_MAIL = '/(?<![a-z])e[^a-z0-9]mail/';

    /** Words that hold `auth` or `token` and are no secret. `Author` begins a word: `authOrKey` is not one. */
    private const string HARMLESS = '/(?:(?<![A-Za-z])(?:author|AUTHOR)|Author)(?!(?i)i[sz])|(?i:authenticated|^token[_-]?type$)/';

    /** A counter of tokens, harmless with a number as its value. */
    private const string COUNTER = '/^(?:max|min|num|total|used|input|output|prompt|completion|cached|reasoning)[_-]?tokens$/';

    /** @var list<string> */
    private array $additionalKeys;

    /**
     * @param list<string> $additionalKeys     extra key fragments to redact (case-insensitive)
     * @param list<string> $additionalPatterns regular expressions, with their delimiters; what each one matches is hidden in the message, in the text of a field and in the message of an exception
     *
     * @throws InvalidArgumentException when a pattern is not a regular expression
     */
    public function __construct(array $additionalKeys = [], private array $additionalPatterns = [])
    {
        $this->additionalKeys = array_values(array_unique(array_map('strtolower', $additionalKeys)));

        foreach ($additionalPatterns as $pattern) {
            if (@preg_match($pattern, '') === false) {
                throw new InvalidArgumentException(sprintf('The additional pattern "%s" of the redactor is not a regular expression.', $pattern));
            }
        }
    }

    /**
     * The patterns the project added, read by the redactor of the texts.
     *
     * @return list<string>
     *
     * @internal
     */
    public function additionalPatterns(): array
    {
        return $this->additionalPatterns;
    }

    /**
     * {@inheritDoc}
     */
    public function redact(array $context): array
    {
        return $this->redactFields(EndlessList::end($context));
    }

    /**
     * @param mixed[] $context
     *
     * @return mixed[]
     */
    private function redactFields(array $context): array
    {
        $result = [];

        foreach ($context as $key => $value) {
            if (is_string($key) && $this->isSensitive($key, $value)) {
                $result[$key] = self::REDACTED;

                continue;
            }

            $result[$key] = is_array($value) ? $this->redactFields($value) : $value;
        }

        return $result;
    }

    private function isSensitive(string $key, mixed $value): bool
    {
        $name = strtolower($key);

        // What a project adds has no exception.
        if ($this->holds($name, $this->additionalKeys)) {
            return true;
        }

        if (is_numeric($value) && preg_match(self::COUNTER, $name) === 1) {
            return false;
        }

        if (preg_match(self::E_MAIL, $name) === 1) {
            return true;
        }

        // The mark keeps what is on each side apart.
        if ($this->holds(strtolower((string) preg_replace(self::HARMLESS, '|', $key)), self::DEFAULT_KEYS)) {
            return true;
        }

        $words = preg_split('/[^A-Za-z]+|(?<=[a-z])(?=[A-Z])|(?<=[A-Z])(?=[A-Z][a-z])/', $key, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $words = array_map('strtolower', $words);

        return array_intersect(self::DEFAULT_WORDS, $words) !== [] || in_array(end($words), self::DEFAULT_LAST_WORDS, true);
    }

    /**
     * @param list<string> $fragments
     */
    private function holds(string $haystack, array $fragments): bool
    {
        $joined = $this->join($haystack);

        foreach ($fragments as $needle) {
            if (str_contains($haystack, $needle)) {
                return true;
            }

            $word = $this->join($needle);

            // Only a fragment of two words: `ssn` is in `class_name` once it is joined.
            if ($word !== $needle && $word !== '' && str_contains($joined, $word)) {
                return true;
            }
        }

        return false;
    }

    private function join(string $key): string
    {
        return str_replace(['_', '-', ' ', '.'], '', $key);
    }
}
