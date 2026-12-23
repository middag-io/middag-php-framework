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
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Sends a request that must not be repeated, such as a POST, on a new connection.
 *
 * curl keeps connections open and, when a reused one closes before any byte of
 * the answer, sends the request again by itself, whatever its method. The
 * server may have received the first one, and the caller sees one call. curl
 * does this only on a reused connection, so a new one keeps it to one delivery.
 *
 * A method that can be repeated (RFC 9110, section 9.2.2) keeps the reuse. A
 * transport other than curl ignores the option.
 *
 * One case stays: with no {@see GuardedHttpClient} in front, curl follows a 307
 * or 308 by itself and can reuse the connection of the first hop. The guarded
 * client follows redirects itself, so each hop is a new request here.
 *
 * @internal
 */
final class SingleDeliveryHttpClient implements HttpClientInterface, ResetInterface
{
    use DecoratorTrait {
        withOptions as private decoratedWithOptions;
    }

    /** The methods a client may repeat: RFC 9110, sections 9.2.1 and 9.2.2. */
    private const array REPEATABLE = ['GET', 'HEAD', 'OPTIONS', 'TRACE', 'PUT', 'DELETE'];

    /** @var array<int, mixed> the caller's default curl options: a request that sets its own replaces them whole */
    private array $curl;

    /**
     * @param array<string, mixed> $options the default options the client was created with
     */
    public function __construct(private HttpClientInterface $client, array $options = [])
    {
        $this->curl = $options['extra']['curl'] ?? [];
    }

    public function request(string $method, string $url, array $options = []): ResponseInterface
    {
        if (\defined('CURLOPT_FRESH_CONNECT') && !\in_array(strtoupper($method), self::REPEATABLE, true)) {
            $options['extra']['curl'] = [\CURLOPT_FRESH_CONNECT => true] + ($options['extra']['curl'] ?? $this->curl);
        }

        return $this->client->request($method, $url, $options);
    }

    public function withOptions(array $options): static
    {
        $clone = $this->decoratedWithOptions($options);
        $clone->curl = $options['extra']['curl'] ?? $this->curl;

        return $clone;
    }
}
