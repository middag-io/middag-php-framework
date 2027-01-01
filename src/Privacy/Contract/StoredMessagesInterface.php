<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Privacy\Contract;

use Middag\Framework\Privacy\StoredMessage;
use Middag\Framework\Privacy\StoredMessagesPlace;

/**
 * Reads the messages that a store keeps, for {@see StoredMessagesPlace}. A host
 * adapter implements it over its own tables.
 *
 * @api
 */
interface StoredMessagesInterface
{
    /**
     * Every message, in an order that does not change, read from the store in
     * pages, or only the ones after the one with this id. One that waits for its time is here too, and so is one that cannot
     * be opened, with no envelope.
     *
     * What is still in the queue comes before what failed. A message that fails
     * for good meanwhile is then found again among the failures; in the other
     * order it would be in neither.
     *
     * An `$after` that is no longer there still says where to go on. When the
     * store cannot tell, it starts again from an earlier message, and never from
     * a later one.
     *
     * Reading takes no message from a worker, and changes nothing. The message
     * that was just given may be removed while the reading goes on.
     *
     * @return iterable<StoredMessage>
     */
    public function messages(?string $after = null): iterable;
}
