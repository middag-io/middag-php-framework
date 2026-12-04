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

use Symfony\Component\Translation\TranslatorBagInterface;

/**
 * The standalone probe: delegates to the catalogue of Symfony's translator.
 * `MessageCatalogue::has()` also looks in the fallback catalogue.
 *
 * @api
 */
final readonly class CatalogueTranslationProbe implements TranslationProbeInterface
{
    public function __construct(private TranslatorBagInterface $bag) {}

    public function has(string $id, ?string $domain = null, ?string $locale = null): bool
    {
        return $this->bag->getCatalogue($locale)->has($id, $domain ?? 'messages');
    }
}
