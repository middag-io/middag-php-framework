<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Bus\Contract;

use Middag\Framework\Bus\Context\Impersonation;

/**
 * Contract for resolving the current user context.
 *
 * Adapters implement using their platform's user system:
 * - Moodle: user_support::get_current_user_id()
 * - WordPress: get_current_user_id()
 *
 * @api
 */
interface UserContextResolverInterface
{
    /**
     * The id of the user who asked for the work in hand, or null when no user
     * asked for it: an anonymous caller, and also a CLI command, a cron or a
     * scheduler run, even while the process holds an authenticated user (a
     * host's cron user, an open session). The bus stamps this answer on what
     * it sends, and a host runs the message as that user; null runs it with
     * no user, never as the system or an administrator (FW-008).
     *
     * An adapter may throw to refuse the work, for example while a user acts
     * as another one; the exception propagates and nothing is sent. Any code
     * that asks the resolver outside the bus handles both answers: null and
     * the exception.
     *
     * An adapter whose ids are integers may narrow the return type to `?int`.
     */
    public function getCurrentUserId(): int|string|null;

    /**
     * Who acts, and the limit of the entry, while a person acts as the one of
     * {@see getCurrentUserId()}; null when nobody acts as another person, and
     * always null when there is no user. The bus stamps this answer beside the
     * id, so the work that is sent keeps the two names and its limit.
     *
     * A host with no such entry answers null. One whose limit does not fit in
     * identifiers throws, and the work is not sent.
     */
    public function getImpersonation(): ?Impersonation;
}
