<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Kernel\Container;

use Closure;
use Middag\Framework\Database\AfterCommitQueue;
use Middag\Framework\Database\OutsideInTransactionException;
use Middag\Framework\Http\Client\OutsideTransactionHttpClient;
use Middag\Framework\Kernel\Container\ApplicationMailPass;
use Middag\Framework\Kernel\Container\OutsideTransactionPass;
use Middag\Framework\Mail\Transport\ApplicationTransport;
use Middag\Framework\Mail\Transport\OutsideTransactionTransport;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use ReflectionProperty;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\ScopingHttpClient;
use Symfony\Component\Mailer\Mailer;
use Symfony\Component\Mailer\Transport\NullTransport;
use Symfony\Component\Mailer\Transport\RoundRobinTransport;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Component\Messenger\Exception\UnrecoverableExceptionInterface;
use Symfony\Component\Mime\Email;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * What leaves is refused while a transaction of the library is open, whoever
 * bound the transport and the client.
 *
 * @internal
 */
#[CoversClass(OutsideTransactionPass::class)]
#[CoversClass(OutsideTransactionHttpClient::class)]
#[CoversClass(OutsideTransactionTransport::class)]
#[CoversClass(OutsideInTransactionException::class)]
final class OutsideTransactionPassTest extends TestCase
{
    #[Test]
    public function whatAHostBindsIsRefusedInsideTheTransactionAndLeavesAfterIt(): void
    {
        $container = $this->container();
        $queue = new AfterCommitQueue(new NullLogger());
        $container->register(AfterCommitQueue::class)->setSynthetic(true)->setPublic(true);
        $container->compile();
        $container->set(AfterCommitQueue::class, $queue);

        foreach ($this->calls($container) as $name => $call) {
            $call();

            $queue->open();
            $refused = null;

            try {
                $call();
            } catch (OutsideInTransactionException $refused) {
            }

            self::assertNotNull($refused, $name);
            self::assertSame('outside_in_transaction', $refused->getErrorCode());
            self::assertNotInstanceOf(TransportExceptionInterface::class, $refused);
            self::assertInstanceOf(UnrecoverableExceptionInterface::class, $refused);
            self::assertStringNotContainsString('example', $refused->getMessage());

            $ran = false;
            $queue->add(static function () use ($call, &$ran): void {
                $call();
                $ran = true;
            });
            self::assertFalse($ran, $name);
            $queue->commit();
            self::assertTrue($ran, $name . ' leaves after the commit.');
        }
    }

    /**
     * The refusal is outside, then the rules of every message, then whatever the
     * application puts around its transport, at any priority.
     */
    #[Test]
    public function theRefusalIsAroundEverythingElse(): void
    {
        $container = $this->container();
        $container->register('app.transport', RoundRobinTransport::class)
            ->setDecoratedService(TransportInterface::class, null, -1024)
            ->setArguments([[new Reference('.inner')]]);
        $container->register(AfterCommitQueue::class, AfterCommitQueue::class)->setArguments([new Definition(NullLogger::class)]);
        $container->addCompilerPass(new ApplicationMailPass());
        $container->compile();

        $order = [];

        for ($service = $container->get(TransportInterface::class); $service instanceof OutsideTransactionTransport || $service instanceof ApplicationTransport; $service = (new ReflectionProperty($service, 'transport'))->getValue($service)) {
            $order[] = $service::class;
        }

        self::assertSame([OutsideTransactionTransport::class, ApplicationTransport::class], $order);
        self::assertInstanceOf(RoundRobinTransport::class, $service);
    }

    #[Test]
    public function aContainerThatKnowsNoTransactionIsNotChanged(): void
    {
        $container = $this->container();
        $container->compile();

        self::assertInstanceOf(ScopingHttpClient::class, $container->get(HttpClientInterface::class));
        self::assertInstanceOf(NullTransport::class, $container->get(TransportInterface::class));
    }

    /**
     * @return array<string, Closure(): mixed>
     */
    private function calls(ContainerBuilder $container): array
    {
        $client = $container->get(HttpClientInterface::class);
        $mailer = $container->get('mailer');
        self::assertInstanceOf(HttpClientInterface::class, $client);
        self::assertInstanceOf(Mailer::class, $mailer);

        return [
            'a call' => static fn (): int => $client->request('GET', 'https://api.example.org/orders')->getStatusCode(),
            'a call with options' => static fn (): int => $client->withOptions(['timeout' => 5])->request('GET', 'https://api.example.org/orders')->getStatusCode(),
            'an e-mail' => static function () use ($mailer): void {
                $mailer->send((new Email())->from('a@example.org')->to('b@example.org')->text('x'));
            },
        ];
    }

    /**
     * As a host does it: the transport is an alias, and the client has a decorator.
     */
    private function container(): ContainerBuilder
    {
        $container = new ContainerBuilder();
        $container->register('host.transport', NullTransport::class);
        $container->setAlias(TransportInterface::class, 'host.transport')->setPublic(true);
        $container->register(HttpClientInterface::class, MockHttpClient::class)->setPublic(true);
        $container->register('host.client', ScopingHttpClient::class)
            ->setDecoratedService(HttpClientInterface::class)
            ->setArguments([new Reference('.inner'), []]);
        $container->register('mailer', Mailer::class)->setArguments([new Reference(TransportInterface::class)])->setPublic(true);
        $container->addCompilerPass(new OutsideTransactionPass());

        return $container;
    }
}
