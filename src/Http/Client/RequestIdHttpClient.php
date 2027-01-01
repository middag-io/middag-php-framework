<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Http\Client;

use Middag\Framework\Observability\RequestId;
use Symfony\Component\HttpClient\DecoratorTrait;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Sends the id of the request ({@see RequestId}) in the calls to other systems,
 * as `X-Request-Id`. A call that brings the header itself keeps it, and outside a
 * request and a message there is nothing to send.
 *
 * The client that the container binds by default has it. A client that a host or
 * a project binds is not changed: wrap it in this class to have the same.
 *
 * @api
 */
final class RequestIdHttpClient implements HttpClientInterface, ResetInterface
{
    use DecoratorTrait;

    public function __construct(
        private HttpClientInterface $client,
        private readonly RequestId $requestId,
    ) {}

    public function request(string $method, string $url, array $options = []): ResponseInterface
    {
        $id = $this->requestId->current();
        $headers = $options['headers'] ?? [];
        $headers = is_array($headers) ? $headers : iterator_to_array($headers);

        if ($id !== null && !$this->isSent($headers)) {
            $options['headers'] = $headers + [RequestId::HEADER => $id];
        }

        return $this->client->request($method, $url, $options);
    }

    /**
     * A header is `name => value`, or one text with both.
     *
     * @param array<mixed> $headers
     */
    private function isSent(array $headers): bool
    {
        foreach ($headers as $name => $value) {
            $name = is_int($name) && is_string($value) ? explode(':', $value, 2)[0] : (string) $name;

            if (strcasecmp(trim($name), RequestId::HEADER) === 0) {
                return true;
            }
        }

        return false;
    }
}
