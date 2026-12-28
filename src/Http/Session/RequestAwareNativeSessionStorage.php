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

use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Session\Storage\Handler\StrictSessionHandler;
use Symfony\Component\HttpFoundation\Session\Storage\NativeSessionStorage;

/**
 * The native storage that resolves the session cookie options when the session
 * starts, not when the service is built.
 *
 * The `Session` service can be resolved before the kernel pushes the request on
 * the stack (the authenticator, the CSRF token storage, a controller factory),
 * so a `Secure` decision taken at construction would read no request and drop
 * the flag on HTTPS. This is what Symfony's `cookie_secure: auto` does: the
 * flag follows the main request when the session opens. The options are
 * resolved again by {@see SessionOptionsResolver} over the ini values captured
 * at construction, so a stricter host value is never loosened and a trusted
 * proxy counts through `Request::isSecure()`.
 *
 * The record is kept under the hash of the session id
 * ({@see HashedIdSessionHandler}), over the save handler of the PHP
 * configuration.
 *
 * @internal
 */
final class RequestAwareNativeSessionStorage extends NativeSessionStorage
{
    /**
     * @param array<string, false|string> $ini the `session.*` values read before the constructor overwrote them
     */
    public function __construct(
        private readonly SessionOptionsResolver $resolver,
        private readonly array $ini,
        private readonly bool $allowSameSiteNone,
        private readonly ?RequestStack $requestStack,
    ) {
        // The strict handler, as Symfony builds it by default, reads the id of the
        // cookie; only the handler inside it knows the key of the record.
        parent::__construct($resolver->resolve($ini, false, $allowSameSiteNone), new StrictSessionHandler(new HashedIdSessionHandler()));
    }

    public function start(): bool
    {
        if (!$this->started && !$this->closed) {
            $secure = $this->requestStack?->getMainRequest()?->isSecure() ?? false;

            if ($secure) {
                $this->setOptions($this->resolver->resolve($this->ini, true, $this->allowSameSiteNone));
            }
        }

        return parent::start();
    }
}
