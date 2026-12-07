<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Kernel\Version;

use Closure;
use Middag\Framework\Kernel\Version\LibraryVersionGuard;
use Middag\Framework\Kernel\Version\LibraryVersionMismatch;
use Middag\Framework\Kernel\Version\LibraryVersionNoticeInterface;
use Middag\Framework\Kernel\Version\NullLibraryVersionNotice;
use Middag\Framework\Tests\Kernel\Version\Fixture\FakeClassLoader;
use Middag\Framework\Tests\Kernel\Version\Fixture\OldClassLoader;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use RuntimeException;
use stdClass;
use Stringable;

/**
 * The library version guard compares the Composer metadata of every
 * registered vendor directory.
 *
 * @internal
 */
#[CoversClass(LibraryVersionGuard::class)]
#[CoversClass(LibraryVersionMismatch::class)]
#[CoversClass(NullLibraryVersionNotice::class)]
final class LibraryVersionGuardTest extends TestCase
{
    private string $root;

    /** @var list<array{string, string, array<mixed>}> */
    private array $logs = [];

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/mfw-guard-' . bin2hex(random_bytes(6));
        mkdir($this->root, 0o777, true);
        FakeClassLoader::$loaders = [];
        $this->logs = [];
    }

    protected function tearDown(): void
    {
        FakeClassLoader::$loaders = [];
        $this->remove($this->root);
    }

    #[Test]
    public function itReturnsOneMismatchPerPackage(): void
    {
        $a = $this->vendor('a', ['middag-io/framework' => $this->pkg('2.1.0.0'), 'middag-io/ui' => $this->pkg('1.0.0.0')]);
        $b = $this->vendor('b', ['middag-io/framework' => $this->pkg('2.0.0.0'), 'middag-io/ui' => $this->pkg('1.0.0.0')], 'acme/b');
        $c = $this->vendor('c', ['middag-io/framework' => $this->pkg('2.2.0.0')], 'acme/c');
        $this->register($a, $b, $c);

        $results = $this->guard()->check('acme/a', $a);

        self::assertCount(1, $results);
        $result = $results[0];
        self::assertSame(LibraryVersionMismatch::KIND_MISMATCH, $result->kind);
        self::assertSame('acme/a', $result->component);
        self::assertSame('middag-io/framework', $result->package);
        self::assertSame('2.1.0.0', $result->expected);
        self::assertSame('2.0.0.0', $result->found);
        self::assertSame('acme/b', $result->lowerComponent);
        self::assertSame($b, $result->otherVendorDir);
    }

    #[Test]
    public function aMatchReturnsAnEmptyList(): void
    {
        $a = $this->vendor('a', ['middag-io/framework' => $this->pkg('2.1.0.0'), 'symfony/http-kernel' => $this->pkg('7.4.25.0')]);
        $b = $this->vendor('b', ['middag-io/framework' => $this->pkg('2.1.0.0'), 'symfony/http-kernel' => $this->pkg('7.4.25.0')]);
        $this->register($a, $b);

        self::assertSame([], $this->guard()->check('acme/a', $a));
        self::assertSame([], $this->logs);
    }

    #[Test]
    public function itCallsTheNoticeChannelOnce(): void
    {
        $notice = $this->recordingNotice();
        $guard = new LibraryVersionGuard($this->logger(), $notice, $this->source());
        $this->mixedPair();

        $guard->check('acme/a', $this->dir('a'));
        $guard->check('acme/a', $this->dir('a'));

        self::assertCount(1, $notice->calls);
    }

    #[Test]
    public function itLogsOnlyWhenTheNoticeIsNew(): void
    {
        $notice = new class implements LibraryVersionNoticeInterface {
            public function notify(LibraryVersionMismatch $mismatch): bool
            {
                return false;
            }
        };
        $this->mixedPair();

        $results = (new LibraryVersionGuard($this->logger(), $notice, $this->source()))->check('acme/a', $this->dir('a'));

        self::assertCount(1, $results);
        self::assertSame([], $this->errorLogs());
    }

    #[Test]
    public function itNeverThrowsOnMissingMetadata(): void
    {
        $guard = new LibraryVersionGuard($this->logger(), new NullLibraryVersionNotice(), static fn (): array => throw new RuntimeException('boom'));

        $results = $guard->check('acme/a', $this->root);

        self::assertCount(1, $results);
        self::assertTrue($results[0]->isUnverifiable());

        $notice = new class implements LibraryVersionNoticeInterface {
            public function notify(LibraryVersionMismatch $mismatch): bool
            {
                throw new RuntimeException('store down');
            }
        };
        $this->mixedPair();
        self::assertCount(1, (new LibraryVersionGuard($this->logger(), $notice, $this->source()))->check('acme/a', $this->dir('a')));
    }

    #[Test]
    public function aComponentThatBootedFirstStillReportsTheMix(): void
    {
        $a = $this->vendor('a', ['middag-io/framework' => $this->pkg('2.1.0.0')]);
        $b = $this->vendor('b', ['middag-io/framework' => $this->pkg('2.0.0.0')], 'acme/b');
        // A registered first and B in front of it, as Composer prepends.
        $this->register($b, $a);

        self::assertCount(1, $this->guard()->check('acme/a', $a));
    }

    #[Test]
    public function aComponentThatBootedSecondReportsTheMix(): void
    {
        $a = $this->vendor('a', ['middag-io/framework' => $this->pkg('2.1.0.0')], 'acme/a');
        $b = $this->vendor('b', ['middag-io/framework' => $this->pkg('2.0.0.0')]);
        $this->register($b, $a);

        $results = $this->guard()->check('acme/b', $b);

        self::assertCount(1, $results);
        self::assertSame('acme/b', $results[0]->lowerComponent);
    }

    #[Test]
    public function aCheckBeforeTheOtherRegistersIsComputedAgain(): void
    {
        $a = $this->vendor('a', ['middag-io/framework' => $this->pkg('2.1.0.0')]);
        $b = $this->vendor('b', ['middag-io/framework' => $this->pkg('2.0.0.0')]);
        $guard = $this->guard();
        $this->register($a);

        self::assertSame([], $guard->check('acme/a', $a));

        $this->register($b, $a);

        self::assertCount(1, $guard->check('acme/a', $a));
    }

    #[Test]
    public function aMixInsideOnePackageIsReported(): void
    {
        $a = $this->vendor('a', ['middag-io/framework' => $this->pkg('2.1.0.0', installPath: $this->root . '/a/vendor/middag-io/framework')]);
        $b = $this->vendor('b', ['middag-io/framework' => $this->pkg('2.0.0.0', installPath: $this->root . '/b/vendor/middag-io/framework')]);
        $this->register($b, $a);
        $suffix = bin2hex(random_bytes(4));
        $this->loadClass($this->root . '/a/vendor/middag-io/framework', 'MixA' . $suffix);
        $this->loadClass($this->root . '/b/vendor/middag-io/framework', 'MixB' . $suffix);

        self::assertCount(1, $this->guard()->check('acme/a', $a));
        self::assertSame('own+other', $this->debugContext()['served_by'] ?? null);
    }

    #[Test]
    public function theOtherComponentNeedNotCallTheGuard(): void
    {
        $this->mixedPair();
        $guard = $this->guard();

        // Only A has a guard; B never calls one.
        self::assertCount(1, $guard->check('acme/a', $this->dir('a')));
    }

    #[Test]
    public function aDevVersionComparesTheReference(): void
    {
        $a = $this->vendor('a', ['middag-io/framework' => $this->pkg('dev-main', 'dev-main', 'aaaaaaa1111')]);
        $b = $this->vendor('b', ['middag-io/framework' => $this->pkg('dev-main', 'dev-main', 'aaaaaaa1111')]);
        $this->register($a, $b);

        self::assertSame([], $this->guard()->check('acme/a', $a));
    }

    #[Test]
    public function aDevReferenceDifferenceIsAnError(): void
    {
        $a = $this->vendor('a', ['middag-io/framework' => $this->pkg('dev-main', 'dev-main', 'aaaaaaa1111')]);
        $b = $this->vendor('b', ['middag-io/framework' => $this->pkg('dev-main', 'dev-main', 'bbbbbbb2222')]);
        $this->register($a, $b);

        $results = $this->guard()->check('acme/a', $a);

        self::assertCount(1, $results);
        self::assertNull($results[0]->lowerComponent);
        self::assertCount(1, $this->errorLogs());
    }

    #[Test]
    public function aLowerVersionIsAnError(): void
    {
        $this->mixedPair();

        $this->guard()->check('acme/a', $this->dir('a'));

        self::assertCount(1, $this->errorLogs());
    }

    #[Test]
    public function aSymfonyMinorDifferenceIsAnError(): void
    {
        $a = $this->vendor('a', ['middag-io/framework' => $this->pkg('2.1.0.0'), 'symfony/http-kernel' => $this->pkg('7.4.25.0', 'v7.4.25')]);
        $b = $this->vendor('b', ['middag-io/framework' => $this->pkg('2.1.0.0'), 'symfony/http-kernel' => $this->pkg('8.1.13.0', 'v8.1.13')], 'acme/b');
        $this->register($a, $b);

        $results = $this->guard()->check('acme/a', $a);

        self::assertCount(1, $results);
        self::assertSame('symfony/http-kernel', $results[0]->package);
        self::assertSame('v7.4.25', $results[0]->expected);
        self::assertSame('acme/a', $results[0]->lowerComponent);
        self::assertCount(1, $this->errorLogs());
    }

    #[Test]
    public function anUnparsableSymfonyVersionIsUnverifiable(): void
    {
        $a = $this->vendor('a', ['middag-io/framework' => $this->pkg('2.1.0.0'), 'symfony/http-kernel' => $this->pkg('7.4.25.0', 'v7.4.25')]);
        $b = $this->vendor('b', ['middag-io/framework' => $this->pkg('2.1.0.0'), 'symfony/http-kernel' => $this->pkg('dev-main', 'dev-main')], 'acme/b');
        $this->register($a, $b);

        $results = $this->guard()->check('acme/a', $a);

        self::assertCount(1, $results);
        self::assertTrue($results[0]->isUnverifiable());
        self::assertStringContainsString('symfony/http-kernel', (string) $results[0]->reason);
        self::assertStringContainsString('dev-main', (string) $results[0]->reason);
    }

    #[Test]
    public function aSymfonyPatchDifferenceGivesNoResult(): void
    {
        $a = $this->vendor('a', ['middag-io/framework' => $this->pkg('2.1.0.0'), 'symfony/http-kernel' => $this->pkg('7.4.25.0')]);
        $b = $this->vendor('b', ['middag-io/framework' => $this->pkg('2.1.0.0'), 'symfony/http-kernel' => $this->pkg('7.4.20.0')]);
        $this->register($a, $b);

        self::assertSame([], $this->guard()->check('acme/a', $a));
    }

    #[Test]
    public function aPolyfillOrContractsMinorDifferenceGivesNoResult(): void
    {
        $a = $this->vendor('a', ['middag-io/framework' => $this->pkg('2.1.0.0'), 'symfony/polyfill-mbstring' => $this->pkg('1.30.0.0'), 'symfony/service-contracts' => $this->pkg('3.8.1.0')]);
        $b = $this->vendor('b', ['middag-io/framework' => $this->pkg('2.1.0.0'), 'symfony/polyfill-mbstring' => $this->pkg('1.33.0.0'), 'symfony/service-contracts' => $this->pkg('3.6.0.0')]);
        $this->register($a, $b);

        self::assertSame([], $this->guard()->check('acme/a', $a));
    }

    #[Test]
    public function aDevRequirementEntryIsSkipped(): void
    {
        $a = $this->vendor('a', ['middag-io/framework' => $this->pkg('2.1.0.0'), 'symfony/var-dumper' => $this->pkg('7.4.0.0', devRequirement: true)]);
        $b = $this->vendor('b', ['middag-io/framework' => $this->pkg('2.1.0.0'), 'symfony/var-dumper' => $this->pkg('8.1.0.0')]);
        $this->register($a, $b);

        self::assertSame([], $this->guard()->check('acme/a', $a));
    }

    #[Test]
    public function aSetWithoutMiddagPackagesIsNotCompared(): void
    {
        $a = $this->vendor('a', ['middag-io/framework' => $this->pkg('2.1.0.0'), 'symfony/http-kernel' => $this->pkg('7.4.25.0')]);
        $plugin = $this->vendor('plugin', ['symfony/http-kernel' => $this->pkg('6.4.0.0')], libraries: false);
        $this->register($a, $plugin);

        self::assertSame([], $this->guard()->check('acme/a', $a));
    }

    #[Test]
    public function aHostCoreSetIsNotCompared(): void
    {
        $a = $this->vendor('a', ['middag-io/framework' => $this->pkg('2.1.0.0'), 'symfony/http-foundation' => $this->pkg('7.4.25.0')]);
        $core = $this->vendor('host-core', ['symfony/http-foundation' => $this->pkg('5.4.0.0'), 'guzzlehttp/guzzle' => $this->pkg('7.0.0.0')], libraries: false);
        $this->register($core, $a);

        self::assertSame([], $this->guard()->check('acme/a', $a));
    }

    #[Test]
    public function aNumericDevBranchComparesTheReference(): void
    {
        $a = $this->vendor('a', ['middag-io/framework' => $this->pkg('2.9999999.9999999.9999999-dev', '2.x-dev', 'aaaaaaa1111')]);
        $b = $this->vendor('b', ['middag-io/framework' => $this->pkg('2.9999999.9999999.9999999-dev', '2.x-dev', 'bbbbbbb2222')]);
        $this->register($a, $b);

        $results = $this->guard()->check('acme/a', $a);

        self::assertCount(1, $results);
        self::assertSame('2.x-dev@aaaaaaa', $results[0]->expected);
        self::assertSame('2.x-dev@bbbbbbb', $results[0]->found);
    }

    #[Test]
    public function theLowerComponentReportsAnErrorToo(): void
    {
        $this->mixedPair();

        $results = $this->guard()->check('acme/b', $this->dir('b'));

        self::assertCount(1, $results);
        self::assertSame('acme/b', $results[0]->lowerComponent);
        self::assertCount(1, $this->errorLogs());
    }

    #[Test]
    public function anUnloadedProbeClassIsNeverAutoloaded(): void
    {
        $this->mixedPair();
        $asked = [];
        $autoloader = static function (string $class) use (&$asked): void {
            $asked[] = $class;
        };
        spl_autoload_register($autoloader);

        try {
            $this->guard()->check('acme/a', $this->dir('a'));
        } finally {
            spl_autoload_unregister($autoloader);
        }

        self::assertSame([], $asked);
    }

    #[Test]
    public function aSymlinkedPackageResolvesToItsSet(): void
    {
        $real = $this->root . '/packages/framework-b';
        mkdir($real, 0o777, true);
        mkdir($this->root . '/b/vendor/middag-io', 0o777, true);
        symlink($real, $this->root . '/b/vendor/middag-io/framework');
        mkdir($this->root . '/a/vendor/middag-io/framework', 0o777, true);
        $a = $this->vendor('a', ['middag-io/framework' => $this->pkg('2.1.0.0', installPath: $this->root . '/a/vendor/middag-io/framework')]);
        $b = $this->vendor('b', ['middag-io/framework' => $this->pkg('2.0.0.0', installPath: $this->root . '/b/vendor/middag-io/framework')]);
        $this->register($b, $a);
        $this->loadClass($real, 'Linked' . bin2hex(random_bytes(4)));

        self::assertCount(1, $this->guard()->check('acme/a', $a));
        self::assertSame('other', $this->debugContext()['served_by'] ?? null);
    }

    #[Test]
    public function anUnreadableThirdSetKeepsTheMismatchOfTheOthers(): void
    {
        $this->mixedPair();
        $broken = $this->root . '/c/vendor';
        mkdir($broken . '/middag-io', 0o777, true);
        $this->register($this->dir('a'), $this->dir('b'), $broken);

        $results = $this->guard()->check('acme/a', $this->dir('a'));

        self::assertCount(2, $results);
        self::assertSame(LibraryVersionMismatch::KIND_MISMATCH, $results[0]->kind);
        self::assertTrue($results[1]->isUnverifiable());
    }

    #[Test]
    public function anUnreadableSetWithoutMiddagPackagesIsNotUnverifiable(): void
    {
        $a = $this->vendor('a', ['middag-io/framework' => $this->pkg('2.1.0.0')]);
        $other = $this->root . '/other/vendor';
        mkdir($other, 0o777, true);
        $this->register($a, $other);

        self::assertSame([], $this->guard()->check('acme/a', $a));
    }

    #[Test]
    public function aTruncatedOrEmptyMetadataFileIsUnreadable(): void
    {
        $a = $this->vendor('a', ['middag-io/framework' => $this->pkg('2.1.0.0')]);
        $empty = $this->root . '/e/vendor';
        mkdir($empty . '/composer', 0o777, true);
        mkdir($empty . '/middag-io', 0o777, true);
        file_put_contents($empty . '/composer/installed.php', '');
        $truncated = $this->root . '/t/vendor';
        mkdir($truncated . '/composer', 0o777, true);
        file_put_contents($truncated . '/composer/installed.php', "<?php return array('root' => array(");
        $noVersions = $this->root . '/n/vendor';
        mkdir($noVersions . '/composer', 0o777, true);
        file_put_contents($noVersions . '/composer/installed.php', "<?php return ['root' => []];");

        self::assertNull(LibraryVersionGuard::registeredSets(FakeClassLoader::class)[$empty] ?? null);

        $this->register($a, $empty, $truncated, $noVersions);
        $results = $this->guard()->check('acme/a', $a);

        self::assertCount(1, $results, 'only the empty set holds a middag-io directory');
        self::assertTrue($results[0]->isUnverifiable());

        $this->register($empty);
        self::assertTrue($this->guard()->check('acme/a', $empty)[0]->isUnverifiable());
    }

    #[Test]
    public function aKeyWithoutRealPathMatchesNothing(): void
    {
        $guard = new LibraryVersionGuard($this->logger(), new NullLibraryVersionNotice(), static fn (): array => [
            'phar:///opt/tool.phar/vendor' => ['versions' => ['middag-io/framework' => ['version' => '2.0.0.0']]],
        ]);

        $results = $guard->check('acme/a', 'phar:///opt/tool.phar/vendor');

        self::assertCount(1, $results);
        self::assertTrue($results[0]->isUnverifiable());
    }

    #[Test]
    public function aSetOfSymlinkedPackagesKeepsItsVendorDirectory(): void
    {
        $real = $this->root . '/packages/b-framework';
        mkdir($real, 0o777, true);
        mkdir($this->root . '/b/vendor/middag-io', 0o777, true);
        symlink($real, $this->root . '/b/vendor/middag-io/framework');
        $a = $this->vendor('a', ['middag-io/framework' => $this->pkg('2.1.0.0')]);
        $b = $this->vendor('b', ['middag-io/framework' => $this->pkg('2.0.0.0', installPath: $this->root . '/b/vendor/middag-io/framework')]);
        $this->register($a, $b);

        $results = $this->guard()->check('acme/a', $a);

        self::assertSame($b, $results[0]->otherVendorDir);
    }

    #[Test]
    public function aComponentWithoutItsOwnSetIsUnverifiable(): void
    {
        $own = $this->root . '/own/vendor';
        mkdir($own, 0o777, true);
        $this->register($own);

        $results = $this->guard()->check('acme/a', $own);

        self::assertCount(1, $results);
        self::assertTrue($results[0]->isUnverifiable());
        self::assertNull($results[0]->package);
    }

    #[Test]
    public function aPackageEntryWithoutVersionIsSkipped(): void
    {
        $a = $this->vendor('a', ['middag-io/framework' => $this->pkg('2.1.0.0'), 'middag-io/replaced' => ['replaced' => ['*']]]);
        $b = $this->vendor('b', ['middag-io/framework' => $this->pkg('2.1.0.0'), 'middag-io/replaced' => $this->pkg('1.0.0.0')]);
        $this->register($a, $b);

        self::assertSame([], $this->guard()->check('acme/a', $a));
    }

    #[Test]
    public function aDevReferenceIsShownWithItsShortHash(): void
    {
        $a = $this->vendor('a', ['middag-io/framework' => $this->pkg('dev-main', 'dev-main', '1a2b3c4d5e6f')]);
        $b = $this->vendor('b', ['middag-io/framework' => $this->pkg('2.0.0.0', '2.0.0')]);
        $this->register($a, $b);

        $results = $this->guard()->check('acme/a', $a);

        self::assertSame('dev-main@1a2b3c4', $results[0]->expected);
        self::assertSame('2.0.0', $results[0]->found);
        self::assertNull($results[0]->lowerComponent);
    }

    #[Test]
    public function aVendorDirThatIsNotRegisteredIsUnverifiable(): void
    {
        $this->mixedPair();
        $elsewhere = $this->vendor('elsewhere', ['middag-io/framework' => $this->pkg('2.1.0.0')]);

        $results = $this->guard()->check('acme/x', $elsewhere);

        self::assertCount(1, $results);
        self::assertTrue($results[0]->isUnverifiable());
    }

    #[Test]
    public function anOldClassLoaderYieldsAnUnverifiableResult(): void
    {
        self::assertNull(LibraryVersionGuard::registeredSets(OldClassLoader::class));

        $guard = new LibraryVersionGuard($this->logger(), new NullLibraryVersionNotice(), static fn (): ?array => LibraryVersionGuard::registeredSets(OldClassLoader::class));
        $results = $guard->check('acme/a', $this->root);

        self::assertCount(1, $results);
        self::assertTrue($results[0]->isUnverifiable());
        self::assertSame('acme/a', $results[0]->component);
    }

    #[Test]
    public function aMissingComposerMethodNeverThrows(): void
    {
        self::assertNull(LibraryVersionGuard::registeredSets('Not\A\Loaded\ClassLoader'));
        self::assertNull(LibraryVersionGuard::registeredSets(stdClass::class));
    }

    #[Test]
    public function noFileOutsideTheRegisteredVendorDirsIsRead(): void
    {
        $a = $this->vendor('a', ['middag-io/framework' => $this->pkg('2.1.0.0')]);
        // A sibling set that is not registered, and an installed.json that disagrees.
        $this->vendor('unregistered', ['middag-io/framework' => $this->pkg('1.0.0.0')]);
        file_put_contents($a . '/composer/installed.json', json_encode(['packages' => [['name' => 'middag-io/framework', 'version' => '0.1.0']]]));
        $this->register($a);

        self::assertSame([], $this->guard()->check('acme/a', $a));
        self::assertSame([$a], array_keys((array) LibraryVersionGuard::registeredSets(FakeClassLoader::class)));
    }

    #[Test]
    public function theWarningLogLineHasNoAbsolutePath(): void
    {
        $this->mixedPair();
        $broken = $this->root . '/c/vendor';
        mkdir($broken . '/middag-io', 0o777, true);
        $this->register($this->dir('a'), $this->dir('b'), $broken);

        $this->guard()->check('acme/a', $this->dir('a'));

        foreach ($this->logs as [$level, $message]) {
            if ('debug' !== $level) {
                self::assertStringNotContainsString($this->root, $message);
                self::assertStringNotContainsString(sys_get_temp_dir(), $message);
            }
        }

        self::assertNotSame([], array_filter($this->logs, static fn (array $log): bool => 'warning' === $log[0]));
    }

    #[Test]
    public function aVersionWithControlCharactersIsCleaned(): void
    {
        $a = $this->vendor('a', ['middag-io/framework' => $this->pkg('2.1.0.0', "2.1.0\e[31m\n" . str_repeat('x', 100))]);
        $b = $this->vendor('b', ['middag-io/framework' => $this->pkg('2.0.0.0')]);
        $this->register($a, $b);

        $result = $this->guard()->check("acme/\x07a", $a)[0];

        self::assertSame('acme/a', $result->component);
        self::assertStringStartsWith('2.1.0[31m', (string) $result->expected);
        self::assertSame(64, mb_strlen((string) $result->expected));
        self::assertDoesNotMatchRegularExpression('/[\x00-\x1F\x7F]/', (string) $result->expected);
    }

    #[Test]
    public function aStandingMismatchIsLoggedOnce(): void
    {
        $this->mixedPair();
        $notice = new NullLibraryVersionNotice();

        // Two guards (two requests in one process) share the notice channel.
        (new LibraryVersionGuard($this->logger(), $notice, $this->source()))->check('acme/a', $this->dir('a'));
        (new LibraryVersionGuard($this->logger(), $notice, $this->source()))->check('acme/a', $this->dir('a'));

        self::assertCount(1, $this->errorLogs());
    }

    private function mixedPair(): void
    {
        $a = $this->vendor('a', ['middag-io/framework' => $this->pkg('2.1.0.0')], 'acme/a');
        $b = $this->vendor('b', ['middag-io/framework' => $this->pkg('2.0.0.0')], 'acme/b');
        $this->register($a, $b);
    }

    private function dir(string $name): string
    {
        return $this->root . '/' . $name . '/vendor';
    }

    /**
     * @param array<string, array<mixed>> $packages
     */
    private function vendor(string $name, array $packages, ?string $rootName = null, bool $libraries = true): string
    {
        $dir = $this->dir($name);
        @mkdir($dir . '/composer', 0o777, true);

        if ($libraries) {
            @mkdir($dir . '/middag-io', 0o777, true);
        }

        file_put_contents($dir . '/composer/installed.php', '<?php return ' . var_export([
            'root' => ['name' => $rootName ?? 'acme/' . $name, 'install_path' => \dirname($dir)],
            'versions' => $packages,
        ], true) . ';');

        return $dir;
    }

    /**
     * @return array<string, mixed>
     */
    private function pkg(string $version, ?string $pretty = null, string $reference = 'abcdef0123456', bool $devRequirement = false, ?string $installPath = null): array
    {
        $entry = ['pretty_version' => $pretty ?? $version, 'version' => $version, 'reference' => $reference, 'type' => 'library', 'dev_requirement' => $devRequirement];

        if (null !== $installPath) {
            $entry['install_path'] = $installPath;
        }

        return $entry;
    }

    private function register(string ...$dirs): void
    {
        FakeClassLoader::$loaders = array_fill_keys($dirs, new stdClass());
    }

    /**
     * @return Closure(): (null|array<string, null|array<mixed>>)
     */
    private function source(): Closure
    {
        return static fn (): ?array => LibraryVersionGuard::registeredSets(FakeClassLoader::class);
    }

    private function guard(): LibraryVersionGuard
    {
        return new LibraryVersionGuard($this->logger(), new NullLibraryVersionNotice(), $this->source());
    }

    private function logger(): AbstractLogger
    {
        $logs = &$this->logs;

        return new class($logs) extends AbstractLogger {
            /** @param list<array{string, string, array<mixed>}> $logs */
            public function __construct(private array &$logs) {}

            public function log(mixed $level, string|Stringable $message, array $context = []): void
            {
                $this->logs[] = [(string) $level, (string) $message, $context];
            }
        };
    }

    /**
     * @return LibraryVersionNoticeInterface&object{calls: list<LibraryVersionMismatch>}
     */
    private function recordingNotice(): LibraryVersionNoticeInterface
    {
        return new class implements LibraryVersionNoticeInterface {
            /** @var list<LibraryVersionMismatch> */
            public array $calls = [];

            public function notify(LibraryVersionMismatch $mismatch): bool
            {
                $this->calls[] = $mismatch;

                return true;
            }
        };
    }

    /**
     * @return list<string>
     */
    private function errorLogs(): array
    {
        return array_values(array_map(
            static fn (array $log): string => $log[1],
            array_filter($this->logs, static fn (array $log): bool => 'error' === $log[0]),
        ));
    }

    /**
     * @return array<mixed>
     */
    private function debugContext(): array
    {
        foreach ($this->logs as [$level, , $context]) {
            if ('debug' === $level) {
                return $context;
            }
        }

        return [];
    }

    private function loadClass(string $dir, string $class): void
    {
        @mkdir($dir, 0o777, true);
        $file = $dir . '/' . $class . '.php';
        file_put_contents($file, "<?php\nnamespace Middag\\Framework\\Tests\\Kernel\\Version\\Probe;\nfinal class {$class} {}\n");

        require $file;
    }

    private function remove(string $path): void
    {
        if (is_link($path) || is_file($path)) {
            unlink($path);

            return;
        }

        if (!is_dir($path)) {
            return;
        }

        foreach ((array) scandir($path) as $entry) {
            if ('.' !== $entry && '..' !== $entry) {
                $this->remove($path . '/' . $entry);
            }
        }

        rmdir($path);
    }
}
