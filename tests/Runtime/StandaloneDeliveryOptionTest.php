<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Runtime;

use Middag\Framework\Bus\Attribute\Delivery;
use Middag\Framework\Bus\Context\FirstDispatchStamp;
use Middag\Framework\Bus\Worker\DeliveryDeadlineException;
use Middag\Framework\Http\Security\AccessDefault;
use Middag\Framework\Kernel\Container\TestServiceContainerPass;
use Middag\Framework\Kernel\Facade\AbstractFacade;
use Middag\Framework\Persistence\Model;
use Middag\Framework\Runtime\Internal\StandaloneBootstrap;
use Middag\Framework\Runtime\NoAuthenticator;
use Middag\Framework\Runtime\StandaloneApp;
use Middag\Framework\Shared\Util\Environment;
use Middag\Framework\Tests\Bus\Fixture\RecordCommand;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Messenger\Exception\NoHandlerForMessageException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\ReceivedStamp;
use Throwable;

/**
 * The `delivery` option of the composition, seen in what the bus does with a
 * message that a worker received: past its total time it does not start.
 *
 * @internal
 */
#[CoversClass(StandaloneApp::class)]
#[CoversClass(StandaloneBootstrap::class)]
final class StandaloneDeliveryOptionTest extends TestCase
{
    private const string APP = __DIR__ . '/../Fixtures/QueueApp';

    protected function setUp(): void
    {
        (new Filesystem())->remove(self::APP . '/var');
    }

    protected function tearDown(): void
    {
        Environment::reset();
        Request::setTrustedHosts([]);
        AbstractFacade::clearResolvedInstances();
        AbstractFacade::setFacadeContainer(null);
        Model::unsetEventDispatcher();
        (new Filesystem())->remove(self::APP . '/var');
    }

    #[Test]
    public function theOptionReachesTheBus(): void
    {
        $this->assertInstanceOf(DeliveryDeadlineException::class, $this->failureOfAMessageOfTenMinutesAgo([RecordCommand::class => new Delivery(deadlineSeconds: 60)]));
    }

    /**
     * Without debug the compiled container is not checked again, so only its key
     * tells that the option changed.
     */
    #[Test]
    public function aChangeOfTheOptionIsNotAnsweredByTheContainerCompiledBefore(): void
    {
        // The message starts, and the application has no handler for it.
        $this->assertInstanceOf(NoHandlerForMessageException::class, $this->failureOfAMessageOfTenMinutesAgo([]));
        $this->assertInstanceOf(DeliveryDeadlineException::class, $this->failureOfAMessageOfTenMinutesAgo([RecordCommand::class => new Delivery(deadlineSeconds: 60)]));
        $this->assertInstanceOf(NoHandlerForMessageException::class, $this->failureOfAMessageOfTenMinutesAgo([RecordCommand::class => new Delivery(deadlineSeconds: 3600)]));
    }

    /**
     * @param array<class-string, Delivery> $delivery
     */
    private function failureOfAMessageOfTenMinutesAgo(array $delivery): ?Throwable
    {
        $app = StandaloneApp::create(
            projectDir: self::APP,
            debug: false,
            authenticator: NoAuthenticator::None,
            accessDefault: AccessDefault::Public,
            environment: 'test',
            trustedHosts: ['^localhost$'],
            databaseUrl: 'pdo-sqlite:///:memory:',
            delivery: $delivery,
        );
        $services = $app->container()->get(TestServiceContainerPass::ID);
        self::assertInstanceOf(ContainerInterface::class, $services);
        $bus = $services->get(MessageBusInterface::class);
        self::assertInstanceOf(MessageBusInterface::class, $bus);

        try {
            $bus->dispatch(new RecordCommand('x'), [new ReceivedStamp('async'), new FirstDispatchStamp(time() - 600)]);
        } catch (Throwable $throwable) {
            return $throwable;
        }

        return null;
    }
}
