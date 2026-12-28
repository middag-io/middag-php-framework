<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Http\Client;

use Symfony\Component\HttpClient\DecoratorTrait;
use Symfony\Component\HttpClient\RetryableHttpClient;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Says how many times {@see RetryableHttpClient} may repeat each request.
 *
 * A request is sent at most {@see self::MAX_ATTEMPTS} times. A write is repeated
 * only when it carries the header `Idempotency-Key`, with which the other system
 * recognises a request that it already received: without it, a write whose answer
 * was lost would happen twice. The key is read from the request and never from
 * the default headers of the client, which would give every write the same one.
 *
 * @internal
 */
final class LimitedRetryHttpClient implements HttpClientInterface, ResetInterface
{
    use DecoratorTrait {
        withOptions as private decoratedWithOptions;
    }

    public const int MAX_ATTEMPTS = 3;

    /** The methods that ask and change nothing: RFC 9110, section 9.2.1. */
    private const array READS = ['GET', 'HEAD', 'OPTIONS', 'TRACE'];

    public function __construct(private HttpClientInterface $client, private int $maxRetries) {}

    public function request(string $method, string $url, array $options = []): ResponseInterface
    {
        $repeatable = \in_array($method, self::READS, true) || self::hasKey($options['headers'] ?? []);
        $options['max_retries'] = $repeatable ? min((int) ($options['max_retries'] ?? $this->maxRetries), self::MAX_ATTEMPTS - 1) : 0;

        return $this->client->request($method, $url, $options);
    }

    public function withOptions(array $options): static
    {
        $clone = $this->decoratedWithOptions($options);
        $clone->maxRetries = (int) ($options['max_retries'] ?? $this->maxRetries);

        return $clone;
    }

    /**
     * @param iterable<int|string, mixed> $headers in the forms that Symfony accepts: by name, or as whole lines
     */
    private static function hasKey(iterable $headers): bool
    {
        foreach ($headers as $name => $value) {
            if (\is_int($name)) {
                [$name, $value] = explode(':', (string) $value, 2) + [1 => ''];
            }

            if ('idempotency-key' === strtolower($name) && '' !== trim(implode('', is_iterable($value) ? [...$value] : [(string) $value]))) {
                return true;
            }
        }

        return false;
    }
}
