<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Logging\Redactor;

use Middag\Framework\Logging\Contract\SecretRedactorInterface;

/**
 * Default secret redactor: replaces values of well-known sensitive keys with a
 * fixed placeholder, recursing into nested arrays.
 *
 * Key matching is case-insensitive and substring-based, so `user_password`,
 * `API_KEY` and `authorizationHeader` all match. A key fragment of two words
 * matches with any separator or none: `private_key` also finds `privateKey`,
 * `PRIVATE-KEY` and `private key`. A short key that is part of common words is
 * matched as a whole word: `sig` and `urlSig`, and not `design`. The built-in
 * key list covers the common credential/token/PII surface; pass
 * `$additionalKeys` to extend it for a specific project, or bind a different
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
        'signature',
        'card_number',
        'cvv',
        'cvc',
        'ssn',
    ];

    /**
     * Built-in sensitive words (lower-case), too short to be matched inside another.
     *
     * @var list<string>
     */
    private const array DEFAULT_WORDS = ['sig'];

    /** @var list<string> */
    private array $sensitiveKeys;

    /**
     * @param list<string> $additionalKeys extra key fragments to redact (case-insensitive)
     */
    public function __construct(array $additionalKeys = [])
    {
        $keys = array_merge(self::DEFAULT_KEYS, $additionalKeys);
        $this->sensitiveKeys = array_values(array_unique(array_map('strtolower', $keys)));
    }

    /**
     * {@inheritDoc}
     */
    public function redact(array $context): array
    {
        $result = [];

        foreach ($context as $key => $value) {
            if (is_string($key) && $this->isSensitive($key)) {
                $result[$key] = self::REDACTED;

                continue;
            }

            $result[$key] = is_array($value) ? $this->redact($value) : $value;
        }

        return $result;
    }

    private function isSensitive(string $key): bool
    {
        $haystack = strtolower($key);
        $joined = $this->join($haystack);

        foreach ($this->sensitiveKeys as $needle) {
            if (str_contains($haystack, $needle)) {
                return true;
            }

            $word = $this->join($needle);

            // Only a fragment of two words: `ssn` is in `class_name` once it is joined.
            if ($word !== $needle && $word !== '' && str_contains($joined, $word)) {
                return true;
            }
        }

        $words = preg_split('/[^A-Za-z]+|(?<=[a-z])(?=[A-Z])/', $key) ?: [];

        return array_intersect(self::DEFAULT_WORDS, array_map('strtolower', $words)) !== [];
    }

    private function join(string $key): string
    {
        return str_replace(['_', '-', ' ', '.'], '', $key);
    }
}
