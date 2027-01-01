<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Exception;

/**
 * The record is already there: the write repeats a key that the table keeps
 * unique.
 *
 * It is a persistence failure with a name of its own, so the work that expects
 * a repeated key catches it and nothing else. The message never carries the
 * text of the database, which names the value; the original exception is the
 * `previous`.
 *
 * Inside a transaction the failure undoes the work, as any other: to insert
 * what may be there, use an upsert.
 *
 * @api
 */
class MiddagDuplicateRecordException extends MiddagPersistenceException {}
