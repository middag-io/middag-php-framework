<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Architecture;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * A default in `src/` carries only a name on the closed list of FW-015: no
 * string literal names the framework outside it. The list holds the reserved
 * internal prefixes and container namespace, and the framework protocol names
 * (the problem type prefix, the `middag:*` console namespace and the header
 * `X-Middag-Accepted`).
 *
 * The literals in {@see self::PENDING} are not on the list and are not
 * accepted: FW-015 records them as open, or as the fallback of a container
 * that knows no component identity.
 *
 * @internal
 */
final class NoComponentIdentityDefaultTest extends TestCase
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
        'user-context middleware id' => '/middag_user_context/',
        'environment variable' => '/MIDDAG_ENV/',
        'problem type prefix (framework protocol, not component identity)' => '/urn:middag:error:/',
        'answer to the client of a full page visit (framework protocol, not component identity)' => '/^X-Middag-Accepted$/',
        'console command namespace (framework protocol, not component identity)' => '/^middag:[a-z-]+:[a-z-]+$/',
    ];

    /**
     * Literals outside the closed list, by file, that FW-015 records as open.
     *
     * @var array<string, list<string>>
     */
    private const array PENDING = [
        // The value of last resort of a container that knows no component identity (FW-015, Component state).
        'Http/Attribute/Csrf.php' => ['middag'],
        'Cache/CacheBindings.php' => ['middag'],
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
        foreach (['urn:middag:error:', 'middag:routes:access', 'middag:rate-limiter:prune', '_middag_csrf', 'middag.form_renderer', 'MIDDAG_ENV', 'X-Middag-Accepted'] as $name) {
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

        self::markTestIncomplete('Open in FW-015: the framework-named literals keep their values until a later FW-015 decision; the fallback of a container without component identity stays.');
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
