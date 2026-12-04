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

use InvalidArgumentException;
use Middag\Framework\Http\Inertia\InertiaFactory;
use Middag\Framework\Http\Inertia\InertiaManager;
use Middag\Framework\Http\Inertia\InertiaResponse;
use Middag\Framework\Http\Inertia\InertiaVersionManager;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use Symfony\Component\HttpFoundation\Request;

/**
 * The app id is written into the HTML bootstrap (the mount element's `id` and
 * the page script's `data-page`). `setAppId()` refuses anything that is not a
 * DOM id token, and the bootstrap escapes the id again, so no path puts markup
 * from the id into the page.
 *
 * @internal
 */
#[CoversClass(InertiaFactory::class)]
#[CoversClass(InertiaResponse::class)]
final class InertiaAppIdEscapeTest extends TestCase
{
    protected function setUp(): void
    {
        InertiaVersionManager::setVersion('v1');
        InertiaManager::flush();
        InertiaFactory::setAppId('app');
    }

    protected function tearDown(): void
    {
        InertiaFactory::setAppId('app');
        InertiaManager::flush();
    }

    #[Test]
    public function aScriptBreakoutIdIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);

        InertiaFactory::setAppId('"><script>alert(1)</script>');
    }

    #[Test]
    public function aRefusedIdLeavesTheConfiguredIdUntouched(): void
    {
        InertiaFactory::setAppId('middag-app');

        try {
            InertiaFactory::setAppId('"><script>alert(1)</script>');
            self::fail('The id must be refused.');
        } catch (InvalidArgumentException) {
            self::assertSame('middag-app', InertiaFactory::getAppId());
        }
    }

    #[Test]
    #[DataProvider('badIds')]
    public function badIdsAreRefused(string $id): void
    {
        $this->expectException(InvalidArgumentException::class);

        InertiaFactory::setAppId($id);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function badIds(): iterable
    {
        yield 'empty' => [''];

        yield 'starts with a digit' => ['1app'];

        yield 'starts with a dash' => ['-app'];

        yield 'space' => ['my app'];

        yield 'double quote' => ['a"b'];

        yield 'single quote' => ["a'b"];

        yield 'angle bracket' => ['a<b'];

        yield 'ampersand' => ['a&b'];

        yield 'trailing newline' => ["app\n"];

        yield 'dot' => ['a.b'];
    }

    #[Test]
    #[DataProvider('goodIds')]
    public function goodIdsAreAccepted(string $id): void
    {
        InertiaFactory::setAppId($id);

        self::assertSame($id, InertiaFactory::getAppId());
        self::assertStringContainsString('<div id="' . $id . '"></div>', $this->html());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function goodIds(): iterable
    {
        yield 'default' => ['app'];

        yield 'dash' => ['middag-app'];

        yield 'underscore and digits' => ['App_2'];
    }

    #[Test]
    public function noPathRendersAScriptFromTheId(): void
    {
        // The validation is the first line of defence; reach past it to prove the
        // bootstrap escapes the id on its own.
        (new ReflectionProperty(InertiaFactory::class, 'appId'))->setValue(null, '"><script>alert(1)</script>');

        $html = $this->html();

        self::assertStringNotContainsString('<script>alert', $html);
        self::assertStringContainsString('&quot;&gt;&lt;script&gt;alert(1)&lt;/script&gt;', $html);
        self::assertSame(1, substr_count($html, '<script'), 'only the bootstrap script tag');
    }

    private function html(): string
    {
        return (string) (new InertiaResponse('Home', ['x' => 1], Request::create('/')))->toResponse()->getContent();
    }
}
