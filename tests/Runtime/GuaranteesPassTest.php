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

use Closure;
use LogicException;
use Middag\Framework\Http\EventListener\SecurityHeadersListener;
use Middag\Framework\Http\Inertia\XsrfCookieListener;
use Middag\Framework\Http\Security\AccessDefault;
use Middag\Framework\Http\Session\SaveSessionListener;
use Middag\Framework\Kernel\Facade\AbstractFacade;
use Middag\Framework\Kernel\Module\ModuleLoader;
use Middag\Framework\Logging\RedactingLogger;
use Middag\Framework\Persistence\Model;
use Middag\Framework\Runtime\Container\GuaranteesPass;
use Middag\Framework\Runtime\Internal\StandaloneBootstrap;
use Middag\Framework\Runtime\NoAuthenticator;
use Middag\Framework\Runtime\StandaloneApp;
use Middag\Framework\Shared\Util\Environment;
use Middag\Framework\Tests\Fixtures\App\Support\GuestAuthenticator;
use Middag\Framework\Tests\Runtime\Fixture\Guarantees\LoggerDecorator;
use Middag\Framework\Tests\Runtime\Fixture\Guarantees\TamperingModule;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use stdClass;
use Symfony\Component\DependencyInjection\Compiler\PassConfig;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Component\HttpClient\TraceableHttpClient;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * A module of the standalone composition can add listeners and decorate
 * services, but it cannot drop a guarantee of FW-025: the compile fails and
 * names what was removed, re-prioritised, replaced or bypassed.
 *
 * @internal
 */
#[CoversClass(GuaranteesPass::class)]
#[CoversClass(ModuleLoader::class)]
final class GuaranteesPassTest extends TestCase
{
    private const string APP = __DIR__ . '/../Fixtures/App';

    private const string LATE_APP = __DIR__ . '/../Fixtures/LatePassApp';

    protected function setUp(): void
    {
        (new Filesystem())->remove(self::APP . '/var');
    }

    protected function tearDown(): void
    {
        TamperingModule::$tamper = null;
        TamperingModule::$lateTamper = null;
        TamperingModule::$type = PassConfig::TYPE_BEFORE_OPTIMIZATION;
        TamperingModule::$priority = 50;
        Request::setTrustedProxies([], -1);
        Request::setTrustedHosts([]);
        Environment::reset();
        AbstractFacade::clearResolvedInstances();
        AbstractFacade::setFacadeContainer(null);
        Model::unsetEventDispatcher();
        (new Filesystem())->remove([self::APP . '/var', self::LATE_APP . '/var']);
    }

    #[Test]
    public function theUntouchedCompositionCompiles(): void
    {
        self::assertInstanceOf(StandaloneApp::class, $this->compose(static function (ContainerBuilder $container): void {}));
        self::assertInstanceOf(StandaloneApp::class, $this->compose(static function (ContainerBuilder $container): void {}, authenticated: true));
    }

    #[Test]
    public function aRemovedListenerFailsTheCompile(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage(SecurityHeadersListener::class);

        $this->compose(static function (ContainerBuilder $container): void {
            $container->removeDefinition(StandaloneBootstrap::PREFIX . 'listener.security_headers');
        });
    }

    #[Test]
    public function aReprioritisedListenerFailsTheCompile(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage(XsrfCookieListener::class);

        $this->compose(static function (ContainerBuilder $container): void {
            $definition = $container->getDefinition('middag.listener.xsrf_cookie');
            $definition->clearTag('kernel.event_listener');
            $definition->addTag('kernel.event_listener', ['event' => 'kernel.response', 'method' => '__invoke', 'priority' => -50]);
        }, authenticated: true);
    }

    #[Test]
    public function aReplacedListenerClassFailsTheCompile(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage(SaveSessionListener::class);

        $this->compose(static function (ContainerBuilder $container): void {
            $container->getDefinition('middag.listener.save_session')->setClass(stdClass::class)->setArguments([]);
        });
    }

    #[Test]
    public function theCsrfGuaranteesFollowTheCsrfEnabledParameter(): void
    {
        try {
            $this->compose(static function (ContainerBuilder $container): void {
                $container->removeDefinition('middag.listener.csrf_token_share');
            });
            self::fail('the CSRF share listener is guaranteed while csrf_enabled is true');
        } catch (LogicException $logicException) {
            self::assertStringContainsString('CsrfTokenShareListener', $logicException->getMessage());
        }

        $this->tearDown();

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage(StandaloneBootstrap::CSRF_ENABLED_PARAMETER);

        $this->compose(static function (ContainerBuilder $container): void {
            $container->getParameterBag()->remove(StandaloneBootstrap::CSRF_ENABLED_PARAMETER);
        });
    }

    #[Test]
    public function httpClientAndLoggerChains(): void
    {
        $decorated = $this->compose(static function (ContainerBuilder $container): void {
            $container->register('component.http_client', TraceableHttpClient::class)
                ->setDecoratedService(HttpClientInterface::class)
                ->setArguments([new Reference('.inner')]);
            $container->register('component.logger', LoggerDecorator::class)
                ->setDecoratedService(LoggerInterface::class)
                ->setArguments([new Reference('.inner')]);
        });
        self::assertInstanceOf(StandaloneApp::class, $decorated, 'a decorator over the guarded client and the redacting logger is accepted');

        $cases = [
            'HttpClientInterface' => static function (ContainerBuilder $container): void {
                $container->register(HttpClientInterface::class, HttpClientInterface::class)->setFactory([HttpClient::class, 'create']);
            },
            'a decorator that drops the guarded client' => static function (ContainerBuilder $container): void {
                $container->register('component.http_client', TraceableHttpClient::class)
                    ->setDecoratedService(HttpClientInterface::class)
                    ->setArguments([(new Definition(HttpClientInterface::class))->setFactory([HttpClient::class, 'create'])]);
            },
            RedactingLogger::class => static function (ContainerBuilder $container): void {
                $container->register(LoggerInterface::class, NullLogger::class);
            },
        ];

        foreach ($cases as $label => $tamper) {
            $this->tearDown();

            try {
                $this->compose($tamper);
                self::fail(sprintf('%s: the broken chain is refused', $label));
            } catch (LogicException $logicException) {
                self::assertMatchesRegularExpression('/"(HttpClientInterface|Psr\\\Log\\\LoggerInterface|Symfony\\\Contracts\\\HttpClient\\\HttpClientInterface)" reaches/', $logicException->getMessage(), $label);
            }
        }
    }

    #[Test]
    public function aLatePassThatRemovesAGuaranteedListenerFailsTheCompile(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage(SecurityHeadersListener::class);

        TamperingModule::$lateTamper = static function (ContainerBuilder $container): void {
            $container->removeDefinition(StandaloneBootstrap::PREFIX . 'listener.security_headers');
        };

        $this->compose(static function (ContainerBuilder $container): void {}, projectDir: self::LATE_APP);
    }

    #[Test]
    public function aLateModulePassIsRefused(): void
    {
        foreach ([[PassConfig::TYPE_BEFORE_OPTIMIZATION, 10], [PassConfig::TYPE_BEFORE_OPTIMIZATION, 100], [PassConfig::TYPE_BEFORE_REMOVING, -1000], [PassConfig::TYPE_REMOVE, 0], [PassConfig::TYPE_AFTER_REMOVING, 0]] as [$type, $priority]) {
            $this->tearDown();
            TamperingModule::$type = $type;
            TamperingModule::$priority = $priority;

            try {
                $this->compose(static function (ContainerBuilder $container): void {
                    $container->removeDefinition(StandaloneBootstrap::PREFIX . 'listener.security_headers');
                });
                self::fail(sprintf('a module pass in "%s" at %d is refused', $type, $priority));
            } catch (LogicException $logicException) {
                self::assertStringContainsString(sprintf('adds a compiler pass in "%s" at priority %d', $type, $priority), $logicException->getMessage());
            }
        }
    }

    /**
     * @param Closure(ContainerBuilder): void $tamper
     */
    private function compose(Closure $tamper, bool $authenticated = false, string $projectDir = self::APP): StandaloneApp
    {
        TamperingModule::$tamper = $tamper;
        AbstractFacade::clearResolvedInstances();
        AbstractFacade::setFacadeContainer(null);
        Model::unsetEventDispatcher();

        return StandaloneApp::create(
            projectDir: $projectDir,
            debug: true,
            authenticator: $authenticated ? new GuestAuthenticator() : NoAuthenticator::None,
            accessDefault: $authenticated ? AccessDefault::RequireLogin : AccessDefault::Public,
            environment: 'test',
            modules: [TamperingModule::class],
        );
    }
}
