<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

$client = 'src/Http/Client';

return [
    'one address inside passes among the others' => [
        ["{$client}/DefaultDestinationGuard.php", 'foreach ($named ? [] : $addresses as $ip) {', 'foreach ($named ? [] : array_slice($addresses, 0, 1) as $ip) {'],
    ],
    'the address that was checked is not the one that is used' => [
        ["{$client}/GuardedHttpClient.php", '$options[\'resolve\'] = [strtolower($bare) => $ip];', '$options[\'resolve\'] = [];'],
    ],
    'the credential follows to another address' => [
        ["{$client}/GuardedHttpClient.php", '$sameOrigin = parse_url($url, \PHP_URL_SCHEME)', '$sameOrigin = true || parse_url($url, \PHP_URL_SCHEME)'],
    ],
    'http leaves' => [
        ["{$client}/GuardedHttpClient.php", "return 'https' === strtolower((string) parse_url(\$url, \\PHP_URL_SCHEME));", 'return true;'],
    ],
    'an answer has no largest size' => [
        ["{$client}/GuardedHttpClient.php", '$maxBytes < $received += \strlen($chunk->getContent())', 'false'],
    ],
    'a write with no answer is told as a failure' => [
        ["{$client}/LostAnswer.php", 'return self::mayHaveArrived($context) ? new UnknownOutcomeException($failure) : $failure;', 'return $failure;'],
    ],
    'a write with no key is repeated' => [
        ["{$client}/LimitedRetryHttpClient.php", '$repeatable = \in_array($method, self::READS, true) || self::hasKey($options[\'headers\'] ?? []);', '$repeatable = true;'],
    ],
    'the call does not say how many repeats it wants' => [
        'by' => ['h40'],
        ["{$client}/LimitedRetryHttpClient.php", "min((int) (\$options['max_retries'] ?? \$this->maxRetries), self::MAX_ATTEMPTS - 1)", 'self::MAX_ATTEMPTS - 1'],
    ],
    'there are nine tries' => [
        'by' => ['h30'],
        ["{$client}/LimitedRetryHttpClient.php", 'public const int MAX_ATTEMPTS = 3;', 'public const int MAX_ATTEMPTS = 9;'],
    ],
    'the key of a write does not leave' => [
        'by' => ['h39'],
        ["{$client}/SingleDeliveryHttpClient.php", 'return $this->client->request($method, $url, $options);', "unset(\$options['normalized_headers']['idempotency-key']); \$options['headers'] = array_filter(\$options['headers'] ?? [], static fn (mixed \$line): bool => !str_contains(strtolower((string) json_encode(\$line)), 'idempotency-key')); return \$this->client->request(\$method, \$url, \$options);"],
    ],
    'a wait that does not fit is made' => [
        ["{$client}/FinalRefusalRetryStrategy.php", '$shouldRetry = $wait <= self::timeLeft($context);', ''],
    ],
];
