<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Translation;

use Middag\Ui\Shared\ValueObject\Translatable;
use Symfony\Component\Translation\TranslatorBagInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The text of a label for the person who sees the page.
 *
 * A text with no translation shows as the reference language, which the
 * translator falls back to. When not even that one has it, the code shows, and
 * the page still opens. The log says each one once in the process.
 *
 * @internal
 */
final readonly class ScreenText
{
    public function __construct(
        private ?TranslatorInterface $translator = null,
        private ?TranslationProbeInterface $probe = null,
        private MissingTexts $missing = new MissingTexts(),
    ) {}

    /**
     * A label with no domain is the text itself.
     */
    public function of(Translatable $label): string
    {
        if ($label->domain === '' || $label->key === '' || !$this->translator instanceof TranslatorInterface) {
            return $label->key;
        }

        $parameters = [];
        foreach ($label->params as $name => $value) {
            $parameters['%' . $name . '%'] = $value;
        }

        $probe = $this->probe ?? ($this->translator instanceof TranslationProbeInterface ? $this->translator : null);

        $locale = $this->translator instanceof TranslatorBagInterface ? MissingTexts::languageOf($this->translator, $label->key, $label->domain) : null;
        $text = $this->translator->trans($label->key, $parameters, $label->domain, $locale);

        // An empty text is one that nobody translated.
        if (trim($text) === '' || ($probe instanceof TranslationProbeInterface && !$probe->has($label->key, $label->domain))) {
            $this->missing->nowhere($label->key, $label->domain, $this->translator->getLocale());

            return trim($text) === '' ? $label->key : $text;
        }

        if ($locale !== null) {
            $this->missing->shownIn($locale, $label->key, $label->domain, $this->translator->getLocale());
        }

        return $text;
    }
}
