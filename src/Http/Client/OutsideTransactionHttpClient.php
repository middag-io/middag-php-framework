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

use Closure;
use Middag\Framework\Database\AfterCommitQueue;
use Middag\Framework\Database\OutsideInTransactionException;
use Symfony\Component\HttpClient\DecoratorTrait;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Refuses a call while a transaction of the library is open. It is around every
 * client that the container binds, the one of a host too.
 *
 * @internal
 */
final class OutsideTransactionHttpClient implements HttpClientInterface, ResetInterface
{
    use DecoratorTrait;

    /**
     * @param Closure(): AfterCommitQueue $transactions built at the first call, because it may need the database
     */
    public function __construct(private HttpClientInterface $client, private readonly Closure $transactions) {}

    public function request(string $method, string $url, array $options = []): ResponseInterface
    {
        $transactions = ($this->transactions)();

        if ($transactions->isInside()) {
            throw new OutsideInTransactionException('A call to another system', $transactions->isOpen());
        }

        return $this->client->request($method, $url, $options);
    }
}
