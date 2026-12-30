<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Privacy;

use BackedEnum;
use InvalidArgumentException;

/**
 * What the erasure of one person did in one place, in numbers of things, as the
 * place counts them: rows, files, messages. It never holds a value that was
 * erased.
 *
 * ```php
 * return PlaceErasure::of(erased: $orders)->withKept(OrderKept::TaxLaw, $invoices);
 * ```
 *
 * @api
 */
final readonly class PlaceErasure
{
    /**
     * @param int                $erased     things that are gone
     * @param int                $anonymized things that stay, and no longer lead to the person
     * @param array<string, int> $kept       code of the reason => how many things stay, with the person in them
     * @param int                $detached   things of others that stay, and no longer point to the person
     * @param array<int, int>    $expiring   days => how many things stay, with the person in them, and are gone by themselves within these days
     */
    private function __construct(
        public int $erased,
        public int $anonymized,
        public array $kept = [],
        public int $detached = 0,
        public array $expiring = [],
    ) {
        if ($erased < 0 || $anonymized < 0 || $detached < 0) {
            throw new InvalidArgumentException('An erasure cannot count fewer than 0 things.');
        }
    }

    /**
     * @param int $erased     things that are gone
     * @param int $anonymized things that stay, and no longer lead to the person
     * @param int $detached   things of others that stay, and no longer point to the person, such as a course whose teacher was erased
     *
     * @throws InvalidArgumentException when a number is negative
     */
    public static function of(int $erased = 0, int $anonymized = 0, int $detached = 0): self
    {
        return new self($erased, $anonymized, detached: $detached);
    }

    /**
     * The place had nothing of the person, or had it erased before.
     */
    public static function nothing(): self
    {
        return new self(0, 0);
    }

    /**
     * The same answer, with things that stay with the person in them. The reason
     * is a case of an enum that the module declares, and its value is a code,
     * such as `tax_law`: the text that a person reads is of the application. The
     * reasons of the framework are only the ones of its own place, {@see StoredMessageKept}. With a count of 0, nothing is added.
     *
     * @throws InvalidArgumentException when the value of the case is not a code, or the count is negative
     */
    public function withKept(BackedEnum $reason, int $count = 1): self
    {
        if (!\is_string($reason->value) || preg_match('/^[a-z][a-z0-9_]*$/D', $reason->value) !== 1) {
            throw new InvalidArgumentException(\sprintf('The reason %s::%s needs a code as its value: a lower-case letter, and then lower-case letters, digits or "_".', $reason::class, $reason->name));
        }

        if ($count < 0) {
            throw new InvalidArgumentException('An erasure cannot keep fewer than 0 things.');
        }

        if ($count === 0) {
            return $this;
        }

        $kept = $this->kept;
        $kept[$reason->value] = ($kept[$reason->value] ?? 0) + $count;

        return new self($this->erased, $this->anonymized, $kept, $this->detached, $this->expiring);
    }

    /**
     * The same answer, with things that stay with the person in them and that
     * are gone by themselves, such as the delivery of an e-mail that the
     * application clears each week. The number is the whole period, and not what
     * is left of it, so calling the erasure again gives the same answer. With a
     * count of 0, nothing is added.
     *
     * @param int $days within how many days they are gone, 1 or more
     *
     * @throws InvalidArgumentException when the days are fewer than 1, or the count is negative
     */
    public function withExpiring(int $days, int $count = 1): self
    {
        if ($days < 1) {
            throw new InvalidArgumentException('What ends by itself says within how many days, 1 or more.');
        }

        if ($count < 0) {
            throw new InvalidArgumentException('An erasure cannot leave fewer than 0 things to end by themselves.');
        }

        if ($count === 0) {
            return $this;
        }

        $expiring = $this->expiring;
        $expiring[$days] = ($expiring[$days] ?? 0) + $count;

        return new self($this->erased, $this->anonymized, $this->kept, $this->detached, $expiring);
    }

    /**
     * Whether there was nothing to erase, to make anonymous or to detach. What
     * was kept and what ends by itself do not count: they are there again each
     * time.
     */
    public function nothingToErase(): bool
    {
        return $this->erased === 0 && $this->anonymized === 0 && $this->detached === 0;
    }
}
