<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Persistence\Query;

use InvalidArgumentException;
use Stringable;

/**
 * A raw SQL fragment the query builder writes into the SQL verbatim.
 *
 * The builder checks every plain-string identifier against an allowlist
 * (names, dotted paths, `*`, `[AS] alias`); an Expression skips that check and
 * lands in the SQL exactly as given. Use it for what the allowlist does not
 * cover: aggregates and functions (`COUNT(*) AS total`, `SUM(amount)`,
 * `LOWER(name)`), wherever a column is accepted as a select item, an ORDER BY
 * or GROUP BY target, the left side of `having()` or the left side of
 * `where()`. Values compared against it are still bound as parameters.
 *
 * SECURITY: the text is not validated, escaped or quoted. Never build an
 * Expression from user input (a request field, a sort parameter, a stored
 * setting a user can edit); map a user's choice onto a fixed list of
 * expressions written in code.
 *
 * @api
 */
final readonly class Expression implements Stringable
{
    /**
     * @throws InvalidArgumentException when $value is empty or whitespace only
     */
    public function __construct(private string $value)
    {
        if (trim($value) === '') {
            throw new InvalidArgumentException('A raw SQL expression must not be empty.');
        }
    }

    public function __toString(): string
    {
        return $this->value;
    }

    /**
     * The SQL text, as given.
     */
    public function getValue(): string
    {
        return $this->value;
    }
}
