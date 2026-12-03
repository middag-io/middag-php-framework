<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Mail;

use InvalidArgumentException;

/**
 * Immutable mail address: an email with an optional display name.
 *
 * Mirrors the shape of symfony/mime's Address so adapters can map it 1:1 onto
 * the host sender (Moodle user objects, WordPress "Name <email>" headers, an
 * SMTP transport) without re-parsing strings.
 *
 * @api
 */
final readonly class Address
{
    public string $email;

    /**
     * Display name, or null when none was given or nothing is left of it.
     */
    public ?string $name;

    /**
     * Like symfony/mime's Address, control characters (CR and LF included)
     * are stripped from the display name and the result is trimmed, so the
     * name can never break a header line; a name left empty becomes null.
     *
     * @throws InvalidArgumentException when the email is empty, has no "@",
     *                                  contains whitespace, a control
     *                                  character (NUL, CR, LF...), a comma or
     *                                  an angle bracket, or has an empty
     *                                  local-part or domain. A comma or a
     *                                  bracket would let one address become
     *                                  several recipients in a header.
     */
    public function __construct(string $email, ?string $name = null)
    {
        if (preg_match('/^[^@\s,<>\x00-\x1F\x7F]+@[^@\s,<>\x00-\x1F\x7F]+$/D', $email) !== 1) {
            throw new InvalidArgumentException(sprintf('"%s" is not a valid email address.', $email));
        }

        $this->email = $email;

        if ($name !== null) {
            $name = trim((string) preg_replace('/[\x00-\x08\x0A-\x1F\x7F]/', '', $name));
        }

        $this->name = $name === '' ? null : $name;
    }

    /**
     * Parse an RFC-style string — `"Jane Doe <jane@example.org>"` or a bare
     * `jane@example.org` — into an Address.
     *
     * @throws InvalidArgumentException when the string is not a valid address
     */
    public static function parse(string $address): self
    {
        if (preg_match('/^\s*(?<name>.*?)\s*<(?<email>[^<>]+)>\s*$/', $address, $matches) === 1) {
            $name = trim($matches['name'], " \t\"'");

            return new self(trim($matches['email']), $name === '' ? null : $name);
        }

        return new self(trim($address));
    }

    /**
     * Render back to the RFC-style string form.
     *
     * Display names containing characters outside RFC 5322 atext (plus space)
     * are emitted as a quoted-string — e.g. `"Doe, Jane" <jane@example.org>`.
     * An unquoted comma would split the address in comma-separated recipient
     * headers (WordPress's wp_mail, SMTP header lists), dropping recipients.
     */
    public function toString(): string
    {
        if ($this->name === null) {
            return $this->email;
        }

        $name = preg_match('/[^A-Za-z0-9 !#$%&\'*+\/=?^_`{|}~.-]/', $this->name) === 1
            ? '"' . addcslashes($this->name, '"\\') . '"'
            : $this->name;

        return sprintf('%s <%s>', $name, $this->email);
    }
}
