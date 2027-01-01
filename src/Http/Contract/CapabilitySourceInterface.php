<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Http\Contract;

/**
 * Where the capabilities of a person are kept, in an application with no host.
 *
 * The application writes it over its own store, such as its table of roles.
 * The session capability checker reads it once in each main request, so a
 * capability that was taken away stops at the next one.
 *
 * @api
 */
interface CapabilitySourceInterface
{
    /**
     * The keys of the capabilities that the person has now, as `#[Auth]`
     * writes them. A person who is unknown or blocked has none.
     *
     * Throw when the store cannot be read, and never answer from an old copy:
     * the access gate then refuses the request and logs the error.
     *
     * @return list<string>
     */
    public function capabilitiesOf(int|string $userId): array;
}
