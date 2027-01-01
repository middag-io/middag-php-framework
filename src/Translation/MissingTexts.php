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

use Middag\Framework\Logging\LogTrace;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Translation\MessageCatalogueInterface;
use Symfony\Component\Translation\TranslatorBagInterface;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Says in the log each text that has no translation: once for each version of the
 * application and each language, in what the requests and the servers share, which
 * is the cache; when the version is not known, once a day; and with no cache, once
 * in the process.
 *
 * @internal
 */
final class MissingTexts implements ResetInterface
{
    /** How many texts one request says, so that a language half done does not fill the log. */
    private const int MAX_LINES = 20;

    /** What is remembered of one language: a key that a value enters would never end. */
    private const int MAX_TOLD = 1000;

    private const int ONE_DAY = 86_400;

    /** @var array<string, array<string, true>> what was said, by language */
    private array $told = [];

    private int $lines = 0;

    private bool $isFull = false;

    public function __construct(
        private readonly ?LoggerInterface $logger = null,
        private readonly ?CacheItemPoolInterface $pool = null,
        private readonly string $version = LogTrace::UNKNOWN,
    ) {}

    /**
     * A new request: it may say more, and reads again what was said.
     */
    public function reset(): void
    {
        $this->lines = 0;
        $this->isFull = false;

        if ($this->pool instanceof CacheItemPoolInterface) {
            $this->told = [];
        }
    }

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
        $mark = $domain . "\0" . $key;
        $this->told[$locale] ??= $this->kept($locale);

        if (isset($this->told[$locale][$mark]) || $this->isFull || count($this->told[$locale]) >= self::MAX_TOLD) {
            return;
        }

        if ($this->lines >= self::MAX_LINES) {
            $this->isFull = true;
            $this->logger?->warning('More texts have no translation than one request says. The next requests say the others, and the command that compares the languages lists all of them.');

            return;
        }

        ++$this->lines;
        $this->told[$locale][$mark] = true;
        $this->logger?->warning($message, ['key' => $key, 'domain' => $domain, 'locale' => $locale]);
        $this->keep($locale);
    }

    /**
     * @return array<string, true>
     */
    private function kept(string $locale): array
    {
        $kept = $this->pool?->getItem($this->nameOf($locale))->get();

        return is_array($kept) ? array_fill_keys(array_filter($kept, is_string(...)), true) : [];
    }

    private function keep(string $locale): void
    {
        if (!$this->pool instanceof CacheItemPoolInterface) {
            return;
        }

        $item = $this->pool->getItem($this->nameOf($locale))->set(array_keys($this->told[$locale]));

        // With no version, nobody knows when the texts changed.
        if ($this->version === LogTrace::UNKNOWN) {
            $item->expiresAfter(self::ONE_DAY);
        }

        $this->pool->save($item);
    }

    private function nameOf(string $locale): string
    {
        return 'texts.missing.' . hash('xxh128', $this->version . "\0" . $locale);
    }
}
