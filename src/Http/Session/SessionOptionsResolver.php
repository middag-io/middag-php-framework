<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Http\Session;

use Symfony\Component\HttpFoundation\Cookie;

/**
 * Computes the `NativeSessionStorage` constructor options and never loosens a
 * value the host hardened.
 *
 * The storage applies its defaults with `ini_set()` without reading the current
 * value, skips `cookie_secure: auto` and returns without a word once headers
 * are sent. The resolver reads the current ini values, states every option that
 * matters and returns only keys the storage accepts on Symfony 7.4 and 8.1.
 *
 * @api
 */
final class SessionOptionsResolver
{
    /** Strictest first. */
    private const array SAME_SITE_ORDER = [Cookie::SAMESITE_STRICT, Cookie::SAMESITE_LAX, Cookie::SAMESITE_NONE];

    /** The ini keys {@see self::currentIni()} reads, without the `session.` prefix. */
    private const array INI_KEYS = [
        'use_strict_mode', 'use_cookies', 'lazy_write', 'use_only_cookies', 'use_trans_sid',
        'cookie_httponly', 'cookie_samesite', 'cookie_secure',
    ];

    /**
     * @param array<string, false|string> $ini               current `session.*` values, keys without the prefix
     * @param bool                        $secure            `Request::isSecure()`, so trusted proxies count
     * @param bool                        $allowSameSiteNone an explicit composition option; `none` is kept only with it and with a
     *                                                       secure cookie: `$secure` or a forced `cookie_secure`
     *
     * @return array<string, int|string> options for `NativeSessionStorage`
     */
    public function resolve(array $ini, bool $secure, bool $allowSameSiteNone = false): array
    {
        $secure = $secure || $this->enabled($ini['cookie_secure'] ?? false);
        $options = [
            'use_strict_mode' => 1,
            'use_cookies' => 1,
            'lazy_write' => 1,
            'cookie_httponly' => 1,
            'cookie_samesite' => $this->sameSite($ini['cookie_samesite'] ?? false, $secure, $allowSameSiteNone),
            // Stated, never inherited from the constructor default. "0", not "":
            // with "" the storage's own session handler still sends a
            // `Cache-Control: max-age=0, private, must-revalidate` header, a
            // second one next to the response's. "0" sends no cache header at
            // all, so the Cache-Control listener owns the one header.
            'cache_limiter' => '0',
            'cache_expire' => 0,
        ];

        if ($secure) {
            $options['cookie_secure'] = 1;
        }

        return $options;
    }

    /**
     * The directives the storage does not accept on every supported line, with
     * the value to force. `NativeSessionStorage` triggers a deprecation for both
     * on 7.4 and does not accept them on 8.x, so the caller applies them with
     * `ini_set()` and never passes them to the storage. A session id never
     * travels in a URL.
     *
     * @param array<string, false|string> $ini
     *
     * @return array<string, string> directive (without the prefix) => value
     */
    public function directivesOutsideStorage(array $ini): array
    {
        $force = [];

        if (!$this->enabled($ini['use_only_cookies'] ?? false)) {
            $force['use_only_cookies'] = '1';
        }

        if ($this->enabled($ini['use_trans_sid'] ?? false)) {
            $force['use_trans_sid'] = '0';
        }

        return $force;
    }

    /**
     * The current values of the `session.*` directives the resolver reads.
     *
     * @return array<string, false|string>
     */
    public static function currentIni(): array
    {
        $ini = [];

        foreach (self::INI_KEYS as $key) {
            $ini[$key] = \ini_get('session.' . $key);
        }

        return $ini;
    }

    private function sameSite(false|string $ini, bool $secure, bool $allowNone): string
    {
        $configured = strtolower(trim((string) $ini));

        if (!\in_array($configured, self::SAME_SITE_ORDER, true)) {
            return Cookie::SAMESITE_LAX;
        }

        if ($configured === Cookie::SAMESITE_NONE) {
            return $allowNone && $secure ? Cookie::SAMESITE_NONE : Cookie::SAMESITE_LAX;
        }

        return $configured;
    }

    private function enabled(false|string $value): bool
    {
        return $value !== false && filter_var($value, \FILTER_VALIDATE_BOOL);
    }
}
