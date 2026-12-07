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

/**
 * One result of {@see LibraryVersionGuard::check()}: a package that two
 * plugins on one site ship in different versions, or a check that could not
 * compare at all.
 *
 * The plugin name, the package, the versions and the reason are plain
 * strings cut to 64 characters with control characters removed. The other
 * vendor directory is an absolute server path, kept for the host adapter,
 * which turns it into a plugin name: it is never shown and never logged above
 * `debug`.
 *
 * @api
 */
final readonly class LibraryVersionMismatch
{
    public const string KIND_MISMATCH = 'mismatch';

    public const string KIND_UNVERIFIABLE = 'unverifiable';

    private const int MAX_LENGTH = 64;

    public string $component;

    public ?string $package;

    public ?string $expected;

    public ?string $found;

    public ?string $lowerComponent;

    public ?string $reason;

    private function __construct(
        public string $kind,
        string $component,
        ?string $package,
        ?string $expected,
        ?string $found,
        ?string $lowerComponent,
        public ?string $otherVendorDir,
        ?string $reason,
    ) {
        $this->component = $this->clean($component);
        $this->package = null === $package ? null : $this->clean($package);
        $this->expected = null === $expected ? null : $this->clean($expected);
        $this->found = null === $found ? null : $this->clean($found);
        $this->lowerComponent = null === $lowerComponent ? null : $this->clean($lowerComponent);
        $this->reason = null === $reason ? null : $this->clean($reason);
    }

    /**
     * A package shipped in two versions: `$expected` is the plugin's own,
     * `$found` the other copy's; `$lowerComponent` is null when a dev version is
     * involved, which has no order.
     */
    public static function mismatch(string $component, string $package, string $expected, string $found, ?string $lowerComponent, string $otherVendorDir): self
    {
        return new self(self::KIND_MISMATCH, $component, $package, $expected, $found, $lowerComponent, $otherVendorDir, null);
    }

    /**
     * The check could not compare, for the given reason.
     */
    public static function unverifiable(string $component, string $reason): self
    {
        return new self(self::KIND_UNVERIFIABLE, $component, null, null, null, null, null, $reason);
    }

    public function isUnverifiable(): bool
    {
        return self::KIND_UNVERIFIABLE === $this->kind;
    }

    /**
     * Plugin, package and both versions; plugin and reason for an
     * unverifiable result. A notice channel records it to report a standing
     * result once.
     */
    public function fingerprint(): string
    {
        $parts = $this->isUnverifiable()
            ? [$this->kind, $this->component, (string) $this->reason]
            : [$this->kind, $this->component, (string) $this->package, (string) $this->expected, (string) $this->found];

        return hash('sha256', implode("\0", $parts));
    }

    private function clean(string $value): string
    {
        $value = (string) preg_replace('/[\x00-\x1F\x7F]/', '', $value);

        return mb_substr($value, 0, self::MAX_LENGTH);
    }
}
