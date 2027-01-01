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

use InvalidArgumentException;
use Middag\Framework\Runtime\StandaloneApp;
use SensitiveParameter;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Exception\ExceptionInterface;

/**
 * To whom the e-mail of this application goes.
 *
 * In production it goes to who it is for. Out of it, a copy of the data has the
 * addresses of real people, so every message goes to one address that somebody
 * declared, and to nobody else; with none declared, nothing goes.
 *
 * With no host, {@see StandaloneApp::create()} binds it by the environment and
 * the option `mailSafeAddress`. In a plugin it is {@see self::everyone()},
 * because a host that says nothing is a production: the adapter binds
 * {@see self::only()} when the host declares another environment.
 *
 * @api
 */
final readonly class MailDestination
{
    private function __construct(
        public bool $isProduction,
        #[SensitiveParameter]
        public ?Address $safe,
    ) {}

    public static function everyone(): self
    {
        return new self(true, null);
    }

    /**
     * @param null|string $address where every message goes; null sends none
     *
     * @throws InvalidArgumentException when it is not an address
     */
    public static function only(#[SensitiveParameter] ?string $address): self
    {
        if ($address === null || trim($address) === '') {
            return new self(false, null);
        }

        try {
            return new self(false, new Address(trim($address)));
        } catch (ExceptionInterface) {
            throw new InvalidArgumentException('The address that receives every e-mail out of production ("mailSafeAddress" with no host) is not an e-mail address.');
        }
    }
}
