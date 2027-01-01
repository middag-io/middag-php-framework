<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Runtime;

use InvalidArgumentException;

/**
 * The security response headers of the standalone composition (FW-025,
 * Security headers).
 *
 * @api
 */
final readonly class SecurityHeaders
{
    /**
     * @param list<string> $frameAncestors  the `frame-ancestors` sources, `'self'` by default
     * @param null|int     $hstsMaxAge      seconds; null sends no HSTS
     * @param null|bool    $redirectToHttps send a request that came in clear to the same address over https; null does it in production
     *
     * @throws InvalidArgumentException for an empty source list, a source with a separator, or a negative max age
     */
    public function __construct(
        public array $frameAncestors = ["'self'"],
        public ?string $referrerPolicy = 'strict-origin-when-cross-origin',
        public ?int $hstsMaxAge = 31536000,
        public ?bool $redirectToHttps = null,
    ) {
        if ([] === $frameAncestors) {
            throw new InvalidArgumentException("The frame-ancestors list cannot be empty; use [\"'none'\"] to refuse every frame.");
        }

        foreach ($frameAncestors as $source) {
            if ('' === $source || 1 === preg_match('/[\s;,]/', $source)) {
                throw new InvalidArgumentException('A frame-ancestors source is a non-empty string without spaces, ";" or ",".');
            }
        }

        if (null !== $hstsMaxAge && $hstsMaxAge < 0) {
            throw new InvalidArgumentException('The HSTS max age cannot be negative.');
        }
    }

    /**
     * @return array{frame_ancestors: list<string>, referrer_policy: null|string, hsts_max_age: null|int, redirect_to_https: null|bool}
     */
    public function toArray(): array
    {
        return [
            'frame_ancestors' => $this->frameAncestors,
            'referrer_policy' => $this->referrerPolicy,
            'hsts_max_age' => $this->hstsMaxAge,
            'redirect_to_https' => $this->redirectToHttps,
        ];
    }
}
