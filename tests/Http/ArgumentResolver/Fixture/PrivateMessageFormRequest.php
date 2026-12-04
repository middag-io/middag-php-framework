<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Http\ArgumentResolver\Fixture;

use Middag\Framework\Http\Request\AbstractFormRequest;
use Symfony\Component\Translation\Loader\ArrayLoader;
use Symfony\Component\Translation\Translator;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * A form request whose custom message names the posted value, which is
 * private, with a Portuguese translator for it.
 *
 * @internal
 */
final class PrivateMessageFormRequest extends AbstractFormRequest
{
    public const string MESSAGE = 'Too short: {{ value }}.';

    public function rules(): array
    {
        return [
            'pin' => new Assert\Length(min: 5, minMessage: self::MESSAGE),
        ];
    }

    public static function translator(): Translator
    {
        $translator = new Translator('pt_BR');
        $translator->addLoader('array', new ArrayLoader());
        $translator->addResource('array', [self::MESSAGE => 'Curto demais: {{ value }}.'], 'pt_BR', 'validators');

        return $translator;
    }
}
