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

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * A default in `src/` carries only a name on the closed list of FW-015: no
 * string literal names the framework outside it. The list holds the reserved
 * internal prefixes and container namespace, and the framework protocol names
 * (the problem type prefix and the `middag:*` console namespace).
 *
 * The literals in {@see self::PENDING} are not on the list and are not
 * accepted: FW-015 records them as open. The product state names are the
 * first mandatory item of the next release candidate.
 *
 * @internal
 */
#[CoversNothing]
final class NoProductIdentityDefaultTest extends TestCase
{
    /**
     * The closed list: each pattern is a name the framework owns.
     *
     * @var array<string, string>
     */
    private const array CLOSED_LIST = [
        'reserved internal key prefix' => '/_middag_\w*/',
        'container namespace' => '/(?<!\w)\.?middag\.[\w.]*/',
        'profiling middleware id' => '/middag_profiling/',
        'environment variable' => '/MIDDAG_ENV/',
        'problem type prefix (framework protocol, not product identity)' => '/urn:middag:error:/',
        'console command namespace (framework protocol, not product identity)' => '/^middag:[a-z-]+:[a-z-]+$/',
    ];

    /**
     * Literals outside the closed list, by file, that FW-015 records as open.
     *
     * @var array<string, list<string>>
     */
    private const array PENDING = [
        // Product state: derive from the product identity (next release candidate).
        'Runtime/SessionCookieOptions.php' => ['MIDDAGSESSID'],
        'Http/Attribute/Csrf.php' => ['middag'],
        'Cache/CacheBindings.php' => ['middag', '/middag-cache'],
        // Framework-named literals not decided on 2026-12-06 (FW-015, Open).
        'Runtime/StandaloneApp.php' => ['middag'],
        'Kernel/ContainerFactory.php' => ['MiddagContainer'],
        'Kernel/Version/LibraryVersionGuard.php' => ['middag-io/', '/middag-io'],
        'Http/DependencyInjection/ReservedListenerPriorityPass.php' => ['Middag\Framework\\\\'],
        'Http/EventListener/RateLimitListener.php' => ['middag_http_%d_%s'],
        'Http/Security/TargetPath.php' => ['_middag.target_path'],
        'Database/Conformance/ConnectionDialectConformanceTestCase.php' => ['middag_kit_items', 'middag_kit_ddl'],
    ];

    #[Test]
    public function everyFrameworkNamedLiteralOfSrcIsOnTheClosedList(): void
    {
        $outside = [];

        foreach ($this->frameworkNamedLiterals() as [$file, $value]) {
            if (!\in_array($value, self::PENDING[$file] ?? [], true)) {
                $outside[] = $file . ': ' . $value;
            }
        }

        self::assertSame([], $outside, 'these literals name the framework outside the FW-015 closed list');
    }

    #[Test]
    public function theClosedListAcceptsTheFrameworkProtocolNames(): void
    {
        foreach (['urn:middag:error:', 'middag:routes:access', 'middag:rate-limiter:prune', '_middag_csrf', 'middag.form_renderer', 'MIDDAG_ENV'] as $name) {
            self::assertFalse($this->outsideTheList($name), $name);
        }

        foreach (['MIDDAGSESSID', 'middag', 'middag-cache', 'acme_middag'] as $name) {
            self::assertTrue($this->outsideTheList($name), $name);
        }
    }

    #[Test]
    public function thePendingNamesAreTheOpenItemsOfFw015(): void
    {
        $found = [];

        foreach ($this->frameworkNamedLiterals() as [$file, $value]) {
            if (\in_array($value, self::PENDING[$file] ?? [], true)) {
                $found[$file][] = $value;
            }
        }

        foreach (self::PENDING as $file => $values) {
            foreach ($values as $value) {
                self::assertContains($value, $found[$file] ?? [], 'a pending name is gone: remove it from PENDING and close the item in FW-015');
            }
        }

        self::markTestIncomplete('Open in FW-015: the session cookie, the default CSRF token id and the cache namespace derive from the product identity in the next release candidate; the other pending literals keep their values until a later FW-015 decision.');
    }

    /**
     * @return list<array{string, string}> the file under `src/` and the literal's value
     */
    private function frameworkNamedLiterals(): array
    {
        $root = \dirname(__DIR__, 2) . '/src';
        $literals = [];

        /** @var SplFileInfo $file */
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root)) as $file) {
            if ('php' !== $file->getExtension()) {
                continue;
            }

            foreach (token_get_all((string) file_get_contents($file->getPathname())) as $token) {
                if (!\is_array($token) || T_CONSTANT_ENCAPSED_STRING !== $token[0]) {
                    continue;
                }

                $value = substr($token[1], 1, -1);

                if ($this->outsideTheList($value)) {
                    $literals[] = [substr($file->getPathname(), \strlen($root) + 1), $value];
                }
            }
        }

        return $literals;
    }

    private function outsideTheList(string $value): bool
    {
        foreach (self::CLOSED_LIST as $pattern) {
            $value = (string) preg_replace($pattern, '', $value);
        }

        return false !== stripos($value, 'middag');
    }
}
