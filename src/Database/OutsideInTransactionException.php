<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Database;

use Middag\Framework\Exception\MiddagException;
use Symfony\Component\Messenger\Exception\UnrecoverableExceptionInterface;

/**
 * An e-mail or a call to another system was asked for inside a transaction of
 * the library, and it did not leave.
 *
 * The transaction may still be undone, and what left does not come back. It also
 * keeps the rows locked while the other system answers. Do it after the commit,
 * with {@see Contract\TransactionManagerInterface::afterCommit()}, when the library
 * opened the transaction. When other code did, its end is not seen and that work
 * does not run. A message goes in both cases, to a queue that is in the same database (`doctrine://`), which is saved
 * with the rest. Any other queue has the message at once, also when the transaction
 * is undone.
 *
 * It is a mistake of the code and not a failure of the network, so it is no
 * `TransportExceptionInterface`, and a worker does not try the message again.
 *
 * @api
 */
final class OutsideInTransactionException extends MiddagException implements UnrecoverableExceptionInterface
{
    public const string CODE = 'outside_in_transaction';

    /**
     * @param string $what           what was refused, with no address and no data of it
     * @param bool   $isOfTheLibrary whether the library opened the transaction, and so sees its commit
     */
    public function __construct(string $what, bool $isOfTheLibrary = true)
    {
        parent::__construct(sprintf(
            $isOfTheLibrary
                ? '%s cannot leave inside a transaction, which may still be undone. Do it in afterCommit() of the transaction manager, or send a message to a queue in the same database.'
                : '%s cannot leave inside a transaction, which may still be undone. The host or other code opened it, so afterCommit() would not run: send a message to a queue in the same database.',
            $what,
        ));
    }

    public function getErrorCode(): string
    {
        return self::CODE;
    }
}
