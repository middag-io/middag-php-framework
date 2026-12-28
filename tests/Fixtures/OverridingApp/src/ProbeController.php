<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Fixtures\OverridingApp\src;

use Doctrine\DBAL\Connection;
use Middag\Framework\Database\Contract\ConnectionAdapterInterface;
use Middag\Framework\Http\Attribute\Auth;
use Symfony\Component\Cache\Adapter\AdapterInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Reports which service the composition resolved for each replaceable default.
 *
 * @internal
 */
final class ProbeController
{
    #[Route('/probe', name: 'probe', methods: ['GET'])]
    #[Auth(login: false)]
    public function probe(#[Autowire(service: 'cache.app')] AdapterInterface $cache, HttpClientInterface $client, Connection $connection, ConnectionAdapterInterface $adapter, UrlGeneratorInterface $urls): JsonResponse
    {
        $marker = $adapter->fetch('SELECT name FROM sqlite_master WHERE name = ?', [ProjectDatabase::MARKER_TABLE]);

        return new JsonResponse([
            'cache' => $cache::class,
            'client' => $client::class,
            'connection' => $connection->getParams()['application_name'] ?? null,
            'adapter' => null !== $marker,
            'urls' => $urls::class,
        ]);
    }
}
