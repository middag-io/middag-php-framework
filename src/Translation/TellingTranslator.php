<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Translation;

use Symfony\Component\Translation\Translator;

/**
 * Symfony's translator, which also says in the log each text that is missing
 * ({@see MissingTexts}). The text that shows is the one that Symfony gives.
 *
 * @internal
 */
final class TellingTranslator extends Translator
{
    private ?MissingTexts $missing = null;

    public function tellTo(MissingTexts $missing): void
    {
        $this->missing = $missing;
    }

    public function trans(?string $id, array $parameters = [], ?string $domain = null, ?string $locale = null): string
    {
        $text = parent::trans($id, $parameters, $domain, $locale);

        if ($this->missing instanceof MissingTexts && $id !== null && $id !== '') {
            $domain ??= 'messages';
            $locale = $locale === null || $locale === '' ? $this->getLocale() : $locale;
            $shown = MissingTexts::languageOf($this, $id, $domain, $locale);
            $shown === null ? $this->missing->nowhere($id, $domain, $locale) : $this->missing->shownIn($shown, $id, $domain, $locale);
        }

        return $text;
    }
}
