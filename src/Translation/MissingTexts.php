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

use Psr\Log\LoggerInterface;
use Symfony\Component\Translation\MessageCatalogueInterface;
use Symfony\Component\Translation\TranslatorBagInterface;

/**
 * Says in the log each text that has no translation, once in the process.
 *
 * @internal
 */
final class MissingTexts
{
    /** What one process remembers of what it said, so the memory has an end. */
    private const int MAX_TOLD = 1000;

    /** @var array<string, true> */
    private array $told = [];

    public function __construct(private readonly ?LoggerInterface $logger = null) {}

    /**
     * The first language that has the text: the one that was asked for, or the
     * next one that it falls back to. Only a translator with catalogues can say it.
     */
    public static function languageOf(TranslatorBagInterface $translator, string $key, string $domain, ?string $locale = null): ?string
    {
        for ($catalogue = $translator->getCatalogue($locale); $catalogue instanceof MessageCatalogueInterface; $catalogue = $catalogue->getFallbackCatalogue()) {
            if ($catalogue->defines($key, $domain) && trim($catalogue->get($key, $domain)) !== '') {
                return $catalogue->getLocale();
            }
        }

        return null;
    }

    /**
     * Another language has it, and shows. `pt` for `pt_BR` is the same language.
     */
    public function shownIn(string $shown, string $key, string $domain, string $locale): void
    {
        if (self::language($shown) !== self::language($locale)) {
            $this->tell('A text has no translation for {locale}, so the one of the reference language shows: {key} ({domain}).', $key, $domain, $locale);
        }
    }

    /**
     * No language has it. Where the id is the sentence itself, as in WordPress,
     * the reference language has no entry and nothing is missing.
     */
    public function nowhere(string $key, string $domain, string $locale): void
    {
        if (preg_match('/^[a-z][^\s]*$/D', $key) === 1) {
            $this->tell('A text has no translation in any language, so its code shows: {key} ({domain}), for {locale}.', $key, $domain, $locale);
        }
    }

    private static function language(string $locale): string
    {
        return strtolower(substr($locale, 0, strcspn($locale, '_-')));
    }

    private function tell(string $message, string $key, string $domain, string $locale): void
    {
        $mark = $locale . "\0" . $domain . "\0" . $key;

        if (isset($this->told[$mark]) || count($this->told) >= self::MAX_TOLD) {
            return;
        }

        $this->told[$mark] = true;
        $this->logger?->warning($message, ['key' => $key, 'domain' => $domain, 'locale' => $locale]);
    }
}
