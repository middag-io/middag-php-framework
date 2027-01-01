<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Kernel;

use Middag\Framework\Form\Contract\FormValidatorInterface;
use Middag\Framework\Http\Client\GuardedHttpClient;
use Middag\Framework\Http\Client\RequestIdHttpClient;
use Middag\Framework\Kernel\FrameworkDefaults;
use Middag\Framework\Security\UnicodePasswordHasher;
use Middag\Framework\Tests\Fixture\Container\PublishForTestPass;
use Middag\Framework\Translation\TranslationProbeInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Http\Client\ClientInterface as Psr18ClientInterface;
use Psr\SimpleCache\CacheInterface as Psr16CacheInterface;
use ReflectionProperty;
use Symfony\Component\Cache\Adapter\AdapterInterface;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Cache\Adapter\FilesystemAdapter;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\RawMessage;
use Symfony\Component\PasswordHasher\Hasher\NativePasswordHasher;
use Symfony\Component\PasswordHasher\PasswordHasherInterface;
use Symfony\Contracts\Cache\CacheInterface as CacheContract;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The FW-023 bindings of {@see FrameworkDefaults}: Symfony contracts for the
 * hasher, mailer, HTTP client, cache and translator, each guarded.
 *
 * @internal
 */
#[CoversClass(FrameworkDefaults::class)]
final class InfrastructureBindingsTest extends TestCase
{
    #[Test]
    public function theDefaultsBindSymfonyContractsForEveryInfrastructureService(): void
    {
        $container = new ContainerBuilder();
        $container->setParameter('kernel.environment', 'test');
        FrameworkDefaults::register($container);
        PublishForTestPass::publish($container, PasswordHasherInterface::class, MailerInterface::class, HttpClientInterface::class, Psr18ClientInterface::class, Psr16CacheInterface::class, CacheContract::class, TranslatorInterface::class, TranslationProbeInterface::class, FormValidatorInterface::class);
        $container->compile();

        self::assertInstanceOf(UnicodePasswordHasher::class, $container->get(PasswordHasherInterface::class));
        self::assertInstanceOf(MailerInterface::class, $container->get(MailerInterface::class));
        self::assertInstanceOf(HttpClientInterface::class, $container->get(HttpClientInterface::class));
        self::assertInstanceOf(Psr18ClientInterface::class, $container->get(Psr18ClientInterface::class));
        self::assertInstanceOf(Psr16CacheInterface::class, $container->get(Psr16CacheInterface::class));
        self::assertInstanceOf(CacheContract::class, $container->get(CacheContract::class));
        self::assertInstanceOf(TranslatorInterface::class, $container->get(TranslatorInterface::class));
        self::assertInstanceOf(TranslationProbeInterface::class, $container->get(TranslationProbeInterface::class));
        self::assertInstanceOf(FormValidatorInterface::class, $container->get(FormValidatorInterface::class));
    }

    /** The hasher that a service receives has the cost of Symfony, so a row with the smallest one is old. */
    #[Test]
    public function theDefaultHasherSaysThatARowWithTheSmallestCostIsOld(): void
    {
        $container = new ContainerBuilder();
        $container->setParameter('kernel.environment', 'test');
        FrameworkDefaults::register($container);
        PublishForTestPass::publish($container, PasswordHasherInterface::class);
        $container->compile();
        $hasher = $container->get(PasswordHasherInterface::class);

        self::assertInstanceOf(PasswordHasherInterface::class, $hasher);
        self::assertTrue($hasher->needsRehash((new NativePasswordHasher(cost: 4))->hash('secret')));
        self::assertFalse($hasher->needsRehash($hasher->hash('secret')));
    }

    #[Test]
    public function theStandaloneMailerDropsMailWithoutAnError(): void
    {
        $container = new ContainerBuilder();
        FrameworkDefaults::register($container);
        PublishForTestPass::publish($container, MailerInterface::class, TransportInterface::class);
        $container->compile();

        $mailer = $container->get(MailerInterface::class);
        $mailer->send((new Email())->from('a@example.com')->to('b@example.com')->subject('s')->text('t'));

        self::assertInstanceOf(TransportInterface::class, $container->get(TransportInterface::class));
        self::assertStringContainsString('null://', (string) $container->get(TransportInterface::class));
    }

    #[Test]
    public function theStandaloneHttpClientIsTheGuardedStack(): void
    {
        $container = new ContainerBuilder();
        FrameworkDefaults::register($container);
        PublishForTestPass::publish($container, HttpClientInterface::class);
        $container->compile();

        $client = $container->get(HttpClientInterface::class);

        self::assertInstanceOf(RequestIdHttpClient::class, $client);
        self::assertInstanceOf(GuardedHttpClient::class, (new ReflectionProperty(RequestIdHttpClient::class, 'client'))->getValue($client));

        $this->expectException(TransportExceptionInterface::class);
        $client->request('GET', 'https://127.0.0.1:1/')->getStatusCode();
    }

    #[Test]
    public function devAndProdBindTheFilesystemPoolUnderTheKernelCacheDirectoryAndTestBindsMemory(): void
    {
        $dir = sys_get_temp_dir() . '/middag-fw-defaults-' . bin2hex(random_bytes(4));

        $prod = new ContainerBuilder();
        $prod->setParameter('kernel.cache_dir', $dir);
        $prod->setParameter('kernel.environment', 'prod');
        FrameworkDefaults::register($prod);
        PublishForTestPass::publish($prod, AdapterInterface::class, 'cache.app', CacheContract::class, Psr16CacheInterface::class);
        $prod->compile();

        self::assertInstanceOf(FilesystemAdapter::class, $prod->get('cache.app'));
        self::assertSame($prod->get(AdapterInterface::class), $prod->get(CacheContract::class));
        $prod->get(Psr16CacheInterface::class)->set('k', 'v');
        self::assertDirectoryExists($dir . '/pools/app');

        $test = new ContainerBuilder();
        $test->setParameter('kernel.environment', 'test');
        FrameworkDefaults::register($test);
        PublishForTestPass::publish($test, 'cache.app');
        $test->compile();
        self::assertInstanceOf(ArrayAdapter::class, $test->get('cache.app'));

        (new Filesystem())->remove($dir);
    }

    #[Test]
    public function aHostBindingIsKeptForEachService(): void
    {
        $hasher = new NativePasswordHasher(cost: 5);
        $container = new ContainerBuilder();
        $container->set(PasswordHasherInterface::class, $hasher);

        $mailer = new class implements MailerInterface {
            public function send(RawMessage $message, ?Envelope $envelope = null): void {}
        };
        $container->set(MailerInterface::class, $mailer);
        FrameworkDefaults::register($container);

        self::assertSame($hasher, $container->get(PasswordHasherInterface::class));
        self::assertSame($mailer, $container->get(MailerInterface::class));
    }
}
