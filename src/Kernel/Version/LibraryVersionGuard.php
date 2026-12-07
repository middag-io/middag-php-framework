<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Kernel\Version;

use Closure;
use Composer\Autoload\ClassLoader;
use Psr\Log\LoggerInterface;
use ReflectionClass;
use Throwable;

/**
 * Checks that every framework-based plugin on a site runs the same versions
 * of the `middag-io/*` libraries and the same minor of the `symfony/*`
 * packages.
 *
 * PHP loads each class once per process, and Composer puts each autoloader in
 * front of the earlier ones, so a class not loaded yet comes from the copy of
 * the plugin that registered last. The guard compares the Composer metadata
 * (`<vendor>/composer/installed.php`) of every registered vendor directory
 * with the plugin's own set, whichever plugin booted first and whether or
 * not the other plugin calls the guard.
 *
 * Only plugin sets are compared: a registered set that holds no
 * `middag-io/*` package (the host's own vendor directory, a third-party
 * plugin) is skipped. A `symfony/*` package is compared by minor (`X.Y`): a
 * different patch gives no result; polyfills, contracts and development-only
 * entries are not compared.
 *
 * The guard reports through a {@see LibraryVersionNoticeInterface} and logs a
 * result only when the channel reports a new fingerprint: a numbered or dev
 * difference and a `symfony/*` minor difference at `error`, an unverifiable
 * check at `warning`. The log line carries no absolute path. It never throws,
 * raises no PHP warning and reads no file but `installed.php` of each
 * registered vendor directory (and, to say which copy serves a package, the
 * file of an already loaded class, never autoloading one).
 *
 * @api
 */
final class LibraryVersionGuard
{
    private const string LIBRARY_VENDOR = 'middag-io/';

    /** @var Closure(): (null|array<string, null|array<mixed>>) */
    private readonly Closure $source;

    /** @var array<string, list<LibraryVersionMismatch>> */
    private array $memo = [];

    /**
     * @param null|Closure(): (null|array<string, null|array<mixed>>) $source the `installed.php` data of each
     *                                                                        registered vendor directory, keyed by
     *                                                                        that directory (null for a set that
     *                                                                        cannot be read), or null when the
     *                                                                        registered directories cannot be listed;
     *                                                                        the default reads Composer's registered
     *                                                                        loaders
     */
    public function __construct(
        private readonly LoggerInterface $logger,
        private readonly LibraryVersionNoticeInterface $notice,
        ?Closure $source = null,
    ) {
        $this->source = $source ?? static fn (): ?array => self::registeredSets(ClassLoader::class);
    }

    /**
     * The `installed.php` data of every vendor directory the given Composer
     * loader class has registered, or null when the class cannot list them.
     *
     * @internal
     *
     * @return null|array<string, null|array<mixed>>
     */
    public static function registeredSets(string $loaderClass): ?array
    {
        if (!class_exists($loaderClass, false) || !method_exists($loaderClass, 'getRegisteredLoaders')) {
            return null;
        }

        try {
            $loaders = $loaderClass::getRegisteredLoaders();
        } catch (Throwable) {
            return null;
        }

        if (!\is_array($loaders)) {
            return null;
        }

        $sets = [];

        foreach (array_keys($loaders) as $dir) {
            if (\is_string($dir)) {
                $sets[$dir] = self::readSet($dir);
            }
        }

        return $sets;
    }

    /**
     * Compares the Composer set of the component with the sets of the other components on the site.
     *
     * An empty list means the comparison ran and found no difference. When the
     * guard cannot compare at all, the list holds one unverifiable result.
     *
     * @param string $component the name of the component, as the notice shows it
     * @param string $vendorDir the component's own vendor directory, a literal path of the component
     *
     * @return list<LibraryVersionMismatch>
     */
    public function check(string $component, string $vendorDir): array
    {
        try {
            $sets = ($this->source)();
        } catch (Throwable) {
            $sets = null;
        }

        if (!\is_array($sets)) {
            return $this->report($component . '|' . $vendorDir . '|none', [LibraryVersionMismatch::unverifiable($component, 'The Composer autoloader cannot list the registered vendor directories.')]);
        }

        $memoKey = $vendorDir . "\0" . implode("\0", array_keys($sets));

        return $this->memo[$memoKey] ?? $this->report($memoKey, $this->compare($component, $vendorDir, $sets));
    }

    /**
     * @param array<string, null|array<mixed>> $sets
     *
     * @return list<LibraryVersionMismatch>
     */
    private function compare(string $component, string $vendorDir, array $sets): array
    {
        $ownReal = realpath($vendorDir);
        $ownKey = null;

        if (false !== $ownReal) {
            foreach (array_keys($sets) as $dir) {
                if (realpath((string) $dir) === $ownReal) {
                    $ownKey = (string) $dir;

                    break;
                }
            }
        }

        if (null === $ownKey) {
            return [LibraryVersionMismatch::unverifiable($component, 'The plugin vendor directory is not a registered Composer vendor directory.')];
        }

        $own = $this->versions($sets[$ownKey]);

        if (null === $own) {
            return [LibraryVersionMismatch::unverifiable($component, 'The Composer metadata of the plugin cannot be read.')];
        }

        $results = [];
        $unreadableComponent = false;
        $others = [];

        foreach ($sets as $dir => $set) {
            $dir = (string) $dir;

            if ($dir === $ownKey) {
                continue;
            }

            $versions = $this->versions($set);

            if (null === $versions) {
                // An unreadable set counts only when it belongs to a plugin.
                if (!$unreadableComponent && is_dir($dir . '/middag-io')) {
                    $unreadableComponent = true;
                }

                continue;
            }

            if (!$this->holdsLibraries($versions)) {
                continue;
            }

            $others[$dir] = ['versions' => $versions, 'name' => $this->rootName($set)];
        }

        foreach ($own as $package => $entry) {
            if (!\is_string($package) || !\is_array($entry) || !\is_string($entry['version'] ?? null)) {
                continue;
            }

            $isLibrary = str_starts_with($package, self::LIBRARY_VENDOR);

            if (!$isLibrary && !$this->isComparedSymfony($package, $entry)) {
                continue;
            }

            foreach ($others as $dir => $other) {
                $theirs = $other['versions'][$package] ?? null;

                if (!\is_array($theirs) || !\is_string($theirs['version'] ?? null)) {
                    continue;
                }

                $mismatch = $isLibrary
                    ? $this->compareLibrary($component, $package, $entry, $theirs, $other['name'], $dir)
                    : $this->compareSymfony($component, $package, $entry, $theirs, $other['name'], $dir);

                if ($mismatch instanceof LibraryVersionMismatch) {
                    if (!$mismatch->isUnverifiable()) {
                        $this->logServingCopy($mismatch, $entry, $theirs);
                    }

                    $results[] = $mismatch;

                    break;
                }
            }
        }

        if ($unreadableComponent) {
            $results[] = LibraryVersionMismatch::unverifiable($component, 'The Composer metadata of another plugin cannot be read.');
        }

        return $results;
    }

    /**
     * @param array<mixed> $own
     * @param array<mixed> $theirs
     */
    private function compareLibrary(string $component, string $package, array $own, array $theirs, string $otherName, string $dir): ?LibraryVersionMismatch
    {
        $ownVersion = (string) $own['version'];
        $theirVersion = (string) $theirs['version'];
        $ownDev = $this->isDev($ownVersion);
        $theirDev = $this->isDev($theirVersion);

        if ($ownDev && $theirDev) {
            if ($ownVersion === $theirVersion && $this->reference($own) === $this->reference($theirs)) {
                return null;
            }

            return LibraryVersionMismatch::mismatch($component, $package, $this->display($own), $this->display($theirs), null, $dir);
        }

        if ($ownDev || $theirDev) {
            return LibraryVersionMismatch::mismatch($component, $package, $this->display($own), $this->display($theirs), null, $dir);
        }

        $order = version_compare($ownVersion, $theirVersion);

        if (0 === $order) {
            return null;
        }

        return LibraryVersionMismatch::mismatch($component, $package, $this->display($own), $this->display($theirs), $order < 0 ? $component : $otherName, $dir);
    }

    /**
     * @param array<mixed> $own
     * @param array<mixed> $theirs
     */
    private function compareSymfony(string $component, string $package, array $own, array $theirs, string $otherName, string $dir): ?LibraryVersionMismatch
    {
        $ownMinor = $this->minor((string) $own['version']);
        $theirMinor = $this->minor((string) $theirs['version']);

        if (null === $ownMinor || null === $theirMinor) {
            return LibraryVersionMismatch::unverifiable($component, sprintf('Unparsable %s: %s vs %s', $package, $this->display($own), $this->display($theirs)));
        }

        if ($ownMinor === $theirMinor) {
            return null;
        }

        return LibraryVersionMismatch::mismatch(
            $component,
            $package,
            $this->display($own),
            $this->display($theirs),
            version_compare($ownMinor, $theirMinor) < 0 ? $component : $otherName,
            $dir,
        );
    }

    /**
     * @param list<LibraryVersionMismatch> $results
     *
     * @return list<LibraryVersionMismatch>
     */
    private function report(string $memoKey, array $results): array
    {
        $this->memo[$memoKey] = $results;

        foreach ($results as $result) {
            try {
                $new = $this->notice->notify($result);
            } catch (Throwable) {
                $new = false;
            }

            if (!$new) {
                continue;
            }

            try {
                if ($result->isUnverifiable()) {
                    $this->logger->warning(\sprintf('The library versions of the site could not be compared for component "%s": %s', $result->component, (string) $result->reason));
                } else {
                    $this->logger->error(\sprintf(
                        'Component "%s" ships %s %s but another component on the site ships %s; %s. The fixes of the higher version may not be active.',
                        $result->component,
                        (string) $result->package,
                        (string) $result->expected,
                        (string) $result->found,
                        null === $result->lowerComponent ? 'a development version has no order' : \sprintf('the lower version comes from "%s"', $result->lowerComponent),
                    ));
                }
            } catch (Throwable) {
                // A failing logger never stops the plugin.
            }
        }

        return $results;
    }

    /**
     * Says, at debug level, which copy serves the classes of the package that
     * are already loaded. It never autoloads a class.
     *
     * @param array<mixed> $own
     * @param array<mixed> $theirs
     */
    private function logServingCopy(LibraryVersionMismatch $mismatch, array $own, array $theirs): void
    {
        $ownPath = \is_string($own['install_path'] ?? null) ? realpath($own['install_path']) : false;
        $theirPath = \is_string($theirs['install_path'] ?? null) ? realpath($theirs['install_path']) : false;

        if (false === $ownPath || false === $theirPath) {
            return;
        }

        $servedBy = [];

        foreach (get_declared_classes() as $class) {
            if (!class_exists($class, false)) {
                continue;
            }

            $file = (new ReflectionClass($class))->getFileName();
            $file = false === $file ? false : realpath($file);

            if (false === $file) {
                continue;
            }

            if (str_starts_with($file, $ownPath . \DIRECTORY_SEPARATOR)) {
                $servedBy['own'] = true;
            } elseif (str_starts_with($file, $theirPath . \DIRECTORY_SEPARATOR)) {
                $servedBy['other'] = true;
            }
        }

        try {
            $this->logger->debug('Library version mismatch: loaded classes of the package.', [
                'component' => $mismatch->component,
                'package' => $mismatch->package,
                'served_by' => [] === $servedBy ? 'none' : implode('+', array_keys($servedBy)),
                'other_vendor_dir' => $mismatch->otherVendorDir,
            ]);
        } catch (Throwable) {
            // A failing logger never stops the plugin.
        }
    }

    /**
     * @return null|array<mixed>
     */
    private static function readSet(string $dir): ?array
    {
        $file = $dir . '/composer/installed.php';

        try {
            if (!is_file($file) || !is_readable($file)) {
                return null;
            }

            $data = include $file;
        } catch (Throwable) {
            return null;
        }

        return \is_array($data) ? $data : null;
    }

    /**
     * @param null|array<mixed> $set
     *
     * @return null|array<mixed>
     */
    private function versions(?array $set): ?array
    {
        if (null === $set || !\is_array($set['versions'] ?? null)) {
            return null;
        }

        return $set['versions'];
    }

    /**
     * @param array<mixed> $versions
     */
    private function holdsLibraries(array $versions): bool
    {
        foreach (array_keys($versions) as $package) {
            if (\is_string($package) && str_starts_with($package, self::LIBRARY_VENDOR)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<mixed> $set
     */
    private function rootName(?array $set): string
    {
        $name = $set['root']['name'] ?? null;

        return \is_string($name) && '' !== $name ? $name : 'another plugin';
    }

    /**
     * @param array<mixed> $entry
     */
    private function isComparedSymfony(string $package, array $entry): bool
    {
        return str_starts_with($package, 'symfony/')
            && !str_starts_with($package, 'symfony/polyfill-')
            && !str_ends_with($package, '-contracts')
            && empty($entry['dev_requirement']);
    }

    private function isDev(string $version): bool
    {
        return str_starts_with($version, 'dev-') || str_ends_with($version, '-dev');
    }

    private function minor(string $version): ?string
    {
        return 1 === preg_match('/^v?(\d+)\.(\d+)/', $version, $match) ? $match[1] . '.' . $match[2] : null;
    }

    /**
     * @param array<mixed> $entry
     */
    private function reference(array $entry): string
    {
        return \is_string($entry['reference'] ?? null) ? $entry['reference'] : '';
    }

    /**
     * The pretty version, with the short reference after a dev version.
     *
     * @param array<mixed> $entry
     */
    private function display(array $entry): string
    {
        $pretty = \is_string($entry['pretty_version'] ?? null) ? $entry['pretty_version'] : (string) $entry['version'];

        if ($this->isDev((string) $entry['version']) && '' !== $this->reference($entry)) {
            return $pretty . '@' . substr($this->reference($entry), 0, 7);
        }

        return $pretty;
    }
}
