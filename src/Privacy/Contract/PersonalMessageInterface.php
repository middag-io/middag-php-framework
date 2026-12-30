<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Privacy\Contract;

use Middag\Framework\Bus\Context\UserContextStamp;
use Middag\Framework\Bus\Contract\CommandInterface;
use Middag\Framework\Privacy\StoredMessagesPlace;

/**
 * A message that says whose data it carries, so {@see StoredMessagesPlace} can
 * give that person a copy of it, or erase it, when it failed and is still kept.
 *
 * It is optional, and a message that carries only ids of things needs none. The
 * {@see UserContextStamp} beside a message says who sent it, which is not the
 * same: a teacher sends the message about a student.
 *
 * @api
 */
interface PersonalMessageInterface extends CommandInterface
{
    /**
     * The id of the account whose data the message carries, never an e-mail or
     * a name, or null when this one is of nobody. A message about two people is
     * of one of them.
     *
     * Who has this id receives the fields of the message, and an erasure
     * removes it: it can no longer be repeated.
     */
    public function personId(): int|string|null;

    /**
     * The fields of `toPayload()` whose value never leaves in a copy, such as a
     * note about another person. The copy still says that the field exists. A
     * field with the name of a secret does not need to be here.
     *
     * @return list<string>
     */
    public function fieldsLeftOut(): array;
}
