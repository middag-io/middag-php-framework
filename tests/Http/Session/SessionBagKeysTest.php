<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Http\Session;

use Middag\Framework\Http\HttpKernelFactory;
use Middag\Framework\Http\Session\HostSessionStorage;
use Middag\Framework\Http\Session\SessionTarget;
use Middag\Framework\Tests\Http\Session\Fixture\ArrayHostSessionStorage;
use Middag\Framework\Tests\Http\Support\ContainerKernel;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\Routing\RouteCollection;

/**
 * The bag storage keys of the session (FW-021): a host, where the products
 * share the user's session, builds the attribute and flash bags with keys of
 * the product, so one product never consumes another's flash, flashed errors or
 * target path; the standalone keeps Symfony's keys.
 *
 * @internal
 */
#[CoversClass(HttpKernelFactory::class)]
final class SessionBagKeysTest extends TestCase
{
    #[Test]
    public function aHostSessionUsesTheProductBagKeys(): void
    {
        $storage = new ArrayHostSessionStorage(save: true);
        $session = $this->session(SessionTarget::Host, [
            'attributes_key' => '_middag_helpdesk_attributes',
            'flash_key' => '_middag_helpdesk_flashes',
        ], $storage);

        $session->set('target', '/tickets');
        $session->getFlashBag()->add('success', 'Saved.');
        $session->save();

        self::assertSame(['target' => '/tickets'], $storage->store['_middag_helpdesk_attributes'] ?? null);
        self::assertSame(['success' => ['Saved.']], $storage->store['_middag_helpdesk_flashes'] ?? null);
        self::assertArrayNotHasKey('_sf2_attributes', $storage->store, 'the default attribute key is not used');
        self::assertArrayNotHasKey('_symfony_flashes', $storage->store, 'the default flash key is not used');
    }

    #[Test]
    public function theStandaloneSessionKeepsTheDefaultKeys(): void
    {
        $session = $this->session(SessionTarget::Standalone, ['mock_storage' => true]);

        self::assertSame('_sf2_attributes', $session->getBag('attributes')->getStorageKey());
        self::assertSame('_symfony_flashes', $session->getFlashBag()->getStorageKey());
    }

    /**
     * @param array<string, mixed> $options
     */
    private function session(SessionTarget $target, array $options, ?HostSessionStorage $storage = null): Session
    {
        $kernel = ContainerKernel::build(
            new RouteCollection(),
            configure: static function (ContainerBuilder $container) use ($target, $options, $storage): void {
                if ($storage instanceof HostSessionStorage) {
                    $container->set('test.host_storage', $storage);
                    $container->register('test.host_storage')->setSynthetic(true)->setPublic(true);
                    $container->setAlias(HostSessionStorage::class, 'test.host_storage')->setPublic(true);
                }

                HttpKernelFactory::registerSession($container, $target, $options);
            },
        );

        if ($storage instanceof HostSessionStorage) {
            $kernel->container->set('test.host_storage', $storage);
        }

        $session = $kernel->container->get(HttpKernelFactory::SESSION_ID);
        self::assertInstanceOf(Session::class, $session);

        return $session;
    }
}
