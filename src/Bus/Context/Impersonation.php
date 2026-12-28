<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Bus\Context;

use InvalidArgumentException;

/**
 * Who acts while a person acts as another person, and the limit of that entry.
 *
 * The work runs in the name of the other person, whose id is the one of
 * {@see UserContextStamp::getUserId()}. This object carries the second name,
 * the one who acts, and what the host needs to rebuild the limit of the entry,
 * such as the id of the one course in which the actor may act as another
 * person.
 *
 * The limit holds identifiers only, simple to keep in a queue, and never data
 * of a person. The framework only carries it: the host applies it when the
 * work runs, and refuses work whose limit it cannot rebuild.
 *
 * @api
 */
final readonly class Impersonation
{
    /**
     * Identifiers only: what the host needs to rebuild the limit of the entry.
     *
     * @var array<string, int|string>
     */
    public array $limit;

    /**
     * @param int|string   $actorId the person who acts
     * @param array<mixed> $limit   a name for each part, and an integer or a non-empty string as its identifier; anything else is refused
     */
    public function __construct(
        public int|string $actorId,
        array $limit = [],
    ) {
        if ('' === $actorId) {
            throw new InvalidArgumentException('The id of who acts must be an integer or a non-empty string.');
        }

        $identifiers = [];

        foreach ($limit as $name => $id) {
            if (!is_string($name) || '' === $name) {
                throw new InvalidArgumentException('Each part of the limit of an impersonation has a name.');
            }

            if ((!is_int($id) && !is_string($id)) || '' === $id) {
                throw new InvalidArgumentException(sprintf('The part "%s" of the limit of an impersonation must be an integer or a non-empty string.', $name));
            }

            $identifiers[$name] = $id;
        }

        $this->limit = $identifiers;
    }
}
