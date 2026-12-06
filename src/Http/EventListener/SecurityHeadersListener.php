<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Http\EventListener;

use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Adds the security headers of the standalone composition (FW-025, Security
 * headers) to every main response, and never overwrites a header the response
 * already carries:
 *
 * - `X-Content-Type-Options: nosniff`, always;
 * - `Content-Security-Policy: frame-ancestors <list>`, always, and nothing else;
 * - `X-Frame-Options: SAMEORIGIN` for exactly `['self']`, `DENY` for exactly
 *   `['none']`, none for any other list;
 * - `Referrer-Policy`, when set;
 * - `Strict-Transport-Security: max-age=<n>` on a secure request outside debug.
 *
 * It runs at -200: after Symfony's `ErrorListener::removeCspHeader` (-128) and
 * the `XSRF-TOKEN` cookie (-100), before the session listeners (-1000).
 *
 * @internal
 */
final readonly class SecurityHeadersListener
{
    /**
     * @param list<string> $frameAncestors
     */
    public function __construct(
        private array $frameAncestors = ["'self'"],
        private ?string $referrerPolicy = 'strict-origin-when-cross-origin',
        private ?int $hstsMaxAge = 31536000,
        private bool $debug = false,
    ) {}

    #[AsEventListener(event: KernelEvents::RESPONSE, priority: -200)]
    public function __invoke(ResponseEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }

        $headers = $event->getResponse()->headers;
        $set = static function (string $name, string $value) use ($headers): void {
            if (!$headers->has($name)) {
                $headers->set($name, $value);
            }
        };

        $set('X-Content-Type-Options', 'nosniff');
        $set('Content-Security-Policy', 'frame-ancestors ' . implode(' ', $this->frameAncestors));

        $frameOptions = match ($this->frameAncestors) {
            ["'self'"] => 'SAMEORIGIN',
            ["'none'"] => 'DENY',
            default => null,
        };

        if (null !== $frameOptions) {
            $set('X-Frame-Options', $frameOptions);
        }

        if (null !== $this->referrerPolicy) {
            $set('Referrer-Policy', $this->referrerPolicy);
        }

        if (null !== $this->hstsMaxAge && !$this->debug && $event->getRequest()->isSecure()) {
            $set('Strict-Transport-Security', 'max-age=' . $this->hstsMaxAge);
        }
    }
}
