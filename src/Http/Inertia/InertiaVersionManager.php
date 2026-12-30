<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Http\Inertia;

use Middag\Ui\Envelope\Contract\ContractEnvelopeInterface;
use Symfony\Component\HttpFoundation\Request;

/**
 * Manages the Inertia version, `{contract}.{build}`.
 *
 * The version is `{contract}.{build}`: the page contract version of
 * middag-io/ui ({@see ContractEnvelopeInterface::VERSION}) and the build part
 * (the manual override, the bundle hash or `dev`). A client holding a page
 * from before a change of either part gets the protocol's 409 and reloads the
 * whole page instead of continuing on a stale page. The reload refreshes the
 * page, not the bundle: a bundle that does not know the server's contract
 * (the ui library upgraded without a rebuild) is the client's own guard to
 * catch. This is an integrity check, not a security boundary.
 *
 * Platform-agnostic: supports manual overrides and an optional
 * adapter-supplied bundle path for hash-based cache busting. The framework
 * never assumes a particular asset-build layout — the Moodle/WP adapter wires
 * the bundle path during boot.
 *
 * Static by design (configuration seam, invariant protocol) — see the rationale
 * on {@see InertiaAdapter}.
 *
 * Host-facing: setting the asset version / bundle path is the documented
 * adapter boot seam, so this is part of the supported integration surface.
 *
 * @api
 */
final class InertiaVersionManager
{
    private static ?string $manualVersion = null;

    private static ?string $bundlePath = null;

    /**
     * Restore the defaults: no manual version and no bundle path.
     */
    public static function reset(): void
    {
        self::$manualVersion = null;
        self::$bundlePath = null;
    }

    /**
     * Set the build part of the version manually (useful for cache busting).
     * {@see self::getVersion()} returns it after the contract version.
     */
    public static function setVersion(string $version): void
    {
        self::$manualVersion = $version;
    }

    /**
     * Configure the absolute path to the compiled frontend bundle.
     *
     * Adapter (Moodle/WP) calls this during boot. When set and the file
     * exists, the build part of {@see self::getVersion()} is an md5 hash of
     * its contents.
     */
    public static function setBundlePath(string $path): void
    {
        self::$bundlePath = $path;
    }

    /**
     * Get the current application version for Inertia payloads.
     *
     * @return string `{contract}.{build}`, the build being the manual override, the bundle hash or `dev`
     */
    public static function getVersion(): string
    {
        return ContractEnvelopeInterface::VERSION . '.' . self::buildVersion();
    }

    /**
     * Whether this is a visit of a page from before the current version. Its answer is a
     * 409 with the address of the page, whatever the action says, and shows nothing.
     *
     * @internal
     */
    public static function isOutdated(Request $request): bool
    {
        return $request->isMethod('GET')
            && $request->headers->has('X-Inertia')
            && $request->headers->has('X-Inertia-Version')
            && $request->headers->get('X-Inertia-Version') !== self::getVersion();
    }

    /**
     * Whether maybe nobody sees the answer: the client or the browser asks for the page
     * before a click, or asks only for its headers. It spends no notice and no field error.
     *
     * @internal
     */
    public static function isOnlyAhead(Request $request): bool
    {
        $purpose = $request->headers->get('Purpose') . ';' . $request->headers->get('Sec-Purpose');

        return $request->isMethod('HEAD') || str_contains(strtolower($purpose), 'prefetch');
    }

    /**
     * The build part of the version: the manual override, the md5 of the
     * bundle when it exists, otherwise `dev`.
     */
    private static function buildVersion(): string
    {
        if (self::$manualVersion !== null) {
            return self::$manualVersion;
        }

        if (self::$bundlePath !== null && file_exists(self::$bundlePath)) {
            $hash = md5_file(self::$bundlePath);

            if ($hash !== false) {
                return $hash;
            }
        }

        return 'dev';
    }
}
