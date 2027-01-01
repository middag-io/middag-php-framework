<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Mail;

use Middag\Framework\Exception\MiddagException;
use Symfony\Component\Messenger\Exception\UnrecoverableExceptionInterface;

/**
 * An e-mail that is refused before it reaches any server, because of how it was
 * written. Nothing was sent, and to send it again gives the same answer, so it
 * is no `TransportExceptionInterface`, and a worker does not try it again.
 *
 * The code is one of the constants. The text has no address and no subject.
 *
 * @api
 */
final class UnsendableEmailException extends MiddagException implements UnrecoverableExceptionInterface
{
    /** The subject has a line break, which would write another header. */
    public const string LINE_BREAK = 'mail_line_break';

    /** The message is a page with no version in plain text. */
    public const string TEXT_REQUIRED = 'mail_text_required';

    private function __construct(string $message, private readonly string $errorCode)
    {
        parent::__construct($message);
    }

    public static function lineBreak(): self
    {
        return new self('The subject of an e-mail has a line break. Nothing was sent.', self::LINE_BREAK);
    }

    public static function textRequired(): self
    {
        return new self('An e-mail with a page needs its version in plain text: give it with text(). Nothing was sent.', self::TEXT_REQUIRED);
    }

    public function getErrorCode(): string
    {
        return $this->errorCode;
    }
}
