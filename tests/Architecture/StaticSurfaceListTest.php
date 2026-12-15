<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Architecture;

use Middag\Framework\Bus\Conformance\ConformanceCommandHandler;
use Middag\Framework\Http\Inertia\InertiaAdapter;
use Middag\Framework\Http\Inertia\InertiaFactory;
use Middag\Framework\Http\Inertia\InertiaManager;
use Middag\Framework\Http\Inertia\InertiaVersionManager;
use Middag\Framework\Http\Response\ErrorEnvelope;
use Middag\Framework\Http\Serializer\ResponseNormalizer;
use Middag\Framework\Http\Serializer\SerializerFactory;
use Middag\Framework\Kernel\ComponentIdentity;
use Middag\Framework\Kernel\Facade\AbstractFacade;
use Middag\Framework\Kernel\HostContext;
use Middag\Framework\Persistence\Model;
use Middag\Framework\Shared\Util\Debug;
use Middag\Framework\Shared\Util\Environment;
use Middag\Framework\Tests\Architecture\Support\StaticSurfaceScanner;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

/**
 * Static mutable state lives only at the points of the closed list of the
 * static-state decision record, each with its seams.
 *
 * @internal
 */
#[CoversNothing]
final class StaticSurfaceListTest extends TestCase
{
    private const string RECORD = 'docs/decisions/FW-016-statics-as-a-bounded-exception.md';

    /**
     * Key (path under `src/` without `.php`, then the member) => the class
     * whose public static methods are the seams, and the seams.
     *
     * @var array<string, array{class-string, list<string>}>
     */
    private const array LIST = [
        'Http/Inertia/InertiaAdapter::$urlResolver' => [InertiaAdapter::class, ['useUrlResolver', 'setUrlGenerator', 'useUrlGenerator', 'reset']],
        'Http/Inertia/InertiaFactory::$htmlBootstrap' => [InertiaFactory::class, ['setHtmlBootstrap', 'reset']],
        'Http/Inertia/InertiaFactory::$appId' => [InertiaFactory::class, ['setAppId', 'reset']],
        'Http/Inertia/InertiaFactory::$requestStack' => [InertiaFactory::class, ['bindRequestStack', 'reset']],
        'Http/Inertia/InertiaVersionManager::$manualVersion' => [InertiaVersionManager::class, ['setVersion', 'reset']],
        'Http/Inertia/InertiaVersionManager::$bundlePath' => [InertiaVersionManager::class, ['setBundlePath', 'reset']],
        'Http/Inertia/InertiaManager::$shared' => [InertiaManager::class, ['share', 'flush']],
        'Persistence/OwnsModelSlot::$resolver' => [Model::class, ['setConnection', 'resetSlot']],
        'Persistence/OwnsModelSlot::$castResolver' => [Model::class, ['setCastResolver', 'resetSlot']],
        'Persistence/OwnsModelSlot::$castInstances' => [Model::class, ['setCastResolver', 'resetSlot']],
        'Persistence/OwnsModelSlot::$dispatcher' => [Model::class, ['setEventDispatcher', 'unsetEventDispatcher', 'resetSlot']],
        'Persistence/OwnsModelSlot::$globalScopes' => [Model::class, ['addGlobalScope', 'resetSlot']],
        'Persistence/OwnsModelSlot::$listeners' => [Model::class, ['flushEventListeners', 'resetSlot']],
        'Persistence/OwnsModelSlot::$mutedEvents' => [Model::class, ['withoutEvents', 'resetSlot']],
        'Kernel/Facade/AbstractFacade::$slots' => [AbstractFacade::class, ['setFacadeContainer', 'clearResolvedInstances']],
        'Kernel/Facade/AbstractFacade::$cached' => [AbstractFacade::class, []],
        'Kernel/HostContext::$context' => [HostContext::class, ['set', 'reset']],
        'Kernel/ComponentIdentity::$fallbackWarned' => [ComponentIdentity::class, ['warnFallbackOnce', 'reset']],
        'Shared/Util/Environment::$hostHint' => [Environment::class, ['reportHostHint', 'reset']],
        'Shared/Util/Debug::$logger' => [Debug::class, ['setRuntime', 'resetRuntime']],
        'Shared/Util/Debug::$configReader' => [Debug::class, ['setRuntime', 'resetRuntime']],
        'Shared/Util/Debug::$intrace' => [Debug::class, ['resetRuntime']],
        'Http/Response/ErrorEnvelope::$debugRequests' => [ErrorEnvelope::class, ['markDebug']],
        'Http/Serializer/SerializerFactory::$metadataFactory' => [SerializerFactory::class, []],
        'Http/Serializer/ResponseNormalizer::$serializer' => [ResponseNormalizer::class, ['use']],
        'Bus/Conformance/ConformanceCommandHandler::$handled' => [ConformanceCommandHandler::class, ['reset']],
    ];

    #[Test]
    public function srcDeclaresNoStaticStateOutsideTheList(): void
    {
        $unlisted = array_diff_key(StaticSurfaceScanner::scan($this->root() . '/src'), self::LIST);

        self::assertSame([], $unlisted, 'A new static point needs a row in the record, a seam and a row in this list.');
    }

    #[Test]
    public function anUnlistedStaticPointFailsTheScan(): void
    {
        $found = StaticSurfaceScanner::scan(__DIR__ . '/Fixture/StaticSurface');

        self::assertArrayHasKey('UnlistedState::$cache', $found);
        self::assertArrayHasKey('UnlistedState::counter()::$calls', $found);
        self::assertSame([], array_intersect_key($found, self::LIST));
    }

    #[Test]
    public function lateStaticBindingIsNotState(): void
    {
        $source = (string) file_get_contents(__DIR__ . '/Fixture/StaticSurface/LateStaticBinding.php');

        self::assertSame([], StaticSurfaceScanner::scanSource($source));
        self::assertSame(['$a', 'run()::$b'], StaticSurfaceScanner::scanSource('<?php trait T { public static ?array $a = null; function run() { static $b; return new static(); } }'));
    }

    #[Test]
    public function everyNameOfAPropertyListIsFoundPastAnArrayOrCallDefault(): void
    {
        self::assertSame(['$a', '$b'], StaticSurfaceScanner::scanSource('<?php class A { private static array $a = [], $b = null; }'));
        self::assertSame(['$a', '$b', '$c'], StaticSurfaceScanner::scanSource('<?php class A { private static array $a = [1, 2], $b = [[3]], $c; }'));
        self::assertSame(['run()::$a', 'run()::$b'], StaticSurfaceScanner::scanSource('<?php function run() { static $a = f(1, 2), $b; }'));
    }

    #[Test]
    public function everyListedPointStillExists(): void
    {
        $found = StaticSurfaceScanner::scan($this->root() . '/src');

        self::assertSame([], array_keys(array_diff_key(self::LIST, $found)), 'A listed point left src/: remove its row here and in the record.');
    }

    #[Test]
    public function everyListedSeamExists(): void
    {
        $missing = [];

        foreach (self::LIST as $key => [$class, $seams]) {
            foreach ($seams as $seam) {
                if (!method_exists($class, $seam)) {
                    $missing[] = $key . ' → ' . $class . '::' . $seam;

                    continue;
                }

                $method = new ReflectionMethod($class, $seam);

                if (!$method->isPublic() || !$method->isStatic()) {
                    $missing[] = $key . ' → ' . $class . '::' . $seam . ' is not public static';
                }
            }
        }

        self::assertSame([], $missing);
    }

    #[Test]
    public function everyListedPointIsNamedInTheRecord(): void
    {
        $record = (string) file_get_contents($this->root() . '/' . self::RECORD);
        $missing = array_values(array_filter(
            array_keys(self::LIST),
            static fn (string $key): bool => !str_contains($record, '`' . $key . '`'),
        ));

        self::assertSame([], $missing);
    }

    private function root(): string
    {
        return \dirname(__DIR__, 2);
    }
}
