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
use Psr\Log\LoggerInterface;
use Symfony\Component\Translation\MessageCatalogueInterface;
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
final class ScreenText
{
    /** What one process remembers of what it said, so the memory has an end. */
    private const int MAX_TOLD = 1000;

    /** @var array<string, true> */
    private array $told = [];

    public function __construct(
        private readonly ?TranslatorInterface $translator = null,
        private readonly ?TranslationProbeInterface $probe = null,
        private readonly ?LoggerInterface $logger = null,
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

        if ($probe instanceof TranslationProbeInterface && !$probe->has($label->key, $label->domain)) {
            // Where the id is the sentence itself, as in WordPress, the
            // reference language has no entry and nothing is missing.
            if (preg_match('/^[a-z][^\s]*$/', $label->key) === 1) {
                $this->tell($label, 'A text of the page has no translation in any language, so its code shows: {key} ({domain}), for {locale}.');
            }
        } elseif ($this->isOfAnotherLanguage($label)) {
            $this->tell($label, 'A text of the page has no translation for {locale}, so the one of the reference language shows: {key} ({domain}).');
        }

        return $this->translator->trans($label->key, $parameters, $label->domain);
    }

    /**
     * Whether the text comes from a language that is not the one of the person.
     * Only a translator with catalogues can say it; `pt` for `pt_BR` is the same
     * language.
     */
    private function isOfAnotherLanguage(Translatable $label): bool
    {
        if (!$this->translator instanceof TranslatorBagInterface) {
            return false;
        }

        $asked = $this->translator->getCatalogue();

        for ($catalogue = $asked; $catalogue instanceof MessageCatalogueInterface; $catalogue = $catalogue->getFallbackCatalogue()) {
            if ($catalogue->defines($label->key, $label->domain)) {
                return self::language($catalogue->getLocale()) !== self::language($asked->getLocale());
            }
        }

        return false;
    }

    private static function language(string $locale): string
    {
        return strtolower(substr($locale, 0, strcspn($locale, '_-')));
    }

    private function tell(Translatable $label, string $message): void
    {
        $locale = $this->translator?->getLocale() ?? '';
        $mark = $locale . "\0" . $label->domain . "\0" . $label->key;

        if (isset($this->told[$mark]) || count($this->told) >= self::MAX_TOLD) {
            return;
        }

        $this->told[$mark] = true;
        $this->logger?->warning($message, ['key' => $label->key, 'domain' => $label->domain, 'locale' => $locale]);
    }
}
