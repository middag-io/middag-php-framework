<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Http\Session;

use SensitiveParameter;
use SessionHandler;

/**
 * The save handler that the PHP configuration names, with each record kept
 * under the SHA-256 of the session id: the server never stores the value of
 * the cookie, and who reads the store cannot enter with what is there.
 *
 * It extends `SessionHandler`, PHP's own way to the handler of
 * `session.save_handler`, so `files`, `redis`, `memcached` or any other one
 * that an extension registers works as before, with its `session.save_path`,
 * its locks and its sweep. The hash is not salted: the id is random and long,
 * so there is no list of likely values to try.
 *
 * @internal
 */
final class HashedIdSessionHandler extends SessionHandler
{
    public function read(#[SensitiveParameter] string $id): false|string
    {
        return parent::read($this->key($id));
    }

    public function write(#[SensitiveParameter] string $id, string $data): bool
    {
        return parent::write($this->key($id), $data);
    }

    public function destroy(#[SensitiveParameter] string $id): bool
    {
        return parent::destroy($this->key($id));
    }

    private function key(#[SensitiveParameter] string $id): string
    {
        return hash('sha256', $id);
    }
}
