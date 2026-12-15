<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Http\Inertia;

use Middag\Framework\Http\Inertia\InertiaAdapter;
use Middag\Framework\Http\Inertia\InertiaFactory;
use Middag\Framework\Http\Inertia\InertiaVersionManager;
use Middag\Ui\Envelope\Contract\ContractEnvelopeInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;

/**
 * The three Inertia configuration classes restore their defaults on reset().
 *
 * @internal
 */
#[CoversClass(InertiaAdapter::class)]
#[CoversClass(InertiaFactory::class)]
#[CoversClass(InertiaVersionManager::class)]
final class InertiaStaticConfigResetTest extends TestCase
{
    protected function setUp(): void
    {
        // Another test may have left a value behind in the static slots.
        InertiaAdapter::reset();
        InertiaFactory::reset();
        InertiaVersionManager::reset();
    }

    protected function tearDown(): void
    {
        InertiaAdapter::reset();
        InertiaFactory::reset();
        InertiaVersionManager::reset();
    }

    #[Test]
    public function theVersionManagerForgetsTheVersionAndTheBundle(): void
    {
        $bundle = tempnam(sys_get_temp_dir(), 'bundle');
        self::assertIsString($bundle);
        file_put_contents($bundle, 'x');

        InertiaVersionManager::setBundlePath($bundle);
        self::assertSame(ContractEnvelopeInterface::VERSION . '.' . md5('x'), InertiaVersionManager::getVersion());
        InertiaVersionManager::setVersion('v9');

        InertiaVersionManager::reset();
        unlink($bundle);

        self::assertSame(ContractEnvelopeInterface::VERSION . '.dev', InertiaVersionManager::getVersion());
    }

    #[Test]
    public function theFactoryForgetsTheBootstrapTheMountIdAndTheStack(): void
    {
        $stack = new RequestStack();
        $stack->push(Request::create('/'));
        InertiaFactory::bindRequestStack($stack);
        InertiaFactory::setAppId('other');
        InertiaFactory::setHtmlBootstrap(static fn (): Response => new Response());

        InertiaFactory::reset();

        self::assertNull(InertiaFactory::getHtmlBootstrap());
        self::assertSame('app', InertiaFactory::getAppId());
        self::assertNull(InertiaFactory::currentRequest());
    }

    #[Test]
    public function theAdapterForgetsTheUrlGenerator(): void
    {
        InertiaAdapter::setUrlGenerator(static fn (string $route): string => '/' . $route);
        self::assertSame('/home', InertiaAdapter::redirect('home')->getTargetUrl());

        InertiaAdapter::reset();

        $this->expectException(RuntimeException::class);
        InertiaAdapter::redirect('home');
    }
}
