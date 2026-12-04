<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Http\Client\Support;

use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;
use Symfony\Contracts\HttpClient\ResponseStreamInterface;

/**
 * A transport that does not honour the `resolve` option: whatever address it
 * is told to use, it connects to the one given here. It models a client whose
 * connection differs from the checked address.
 *
 * @internal
 */
final readonly class RedirectsResolveClient implements HttpClientInterface
{
    public function __construct(private HttpClientInterface $inner, private string $connectTo) {}

    public function request(string $method, string $url, array $options = []): ResponseInterface
    {
        foreach ($options['resolve'] ?? [] as $host => $ip) {
            $options['resolve'][$host] = $this->connectTo;
        }

        return $this->inner->request($method, $url, $options);
    }

    public function stream(iterable|ResponseInterface $responses, ?float $timeout = null): ResponseStreamInterface
    {
        return $this->inner->stream($responses, $timeout);
    }

    public function withOptions(array $options): static
    {
        return new self($this->inner->withOptions($options), $this->connectTo);
    }
}
