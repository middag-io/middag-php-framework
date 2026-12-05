<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Conformance\Violation;

use Middag\Framework\Translation\Conformance\TranslatorConformanceTestCase;
use Middag\Framework\Translation\StandaloneTranslator;
use Middag\Framework\Translation\TranslationProbeInterface;
use PHPUnit\Framework\Attributes\CoversNothing;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * A host whose lookup echoes the id for a missing string, so `has()` is always true.
 *
 * @internal
 */
#[CoversNothing]
final class TranslatorViolation extends TranslatorConformanceTestCase implements ViolatesTheKit
{
    private const string ID = 'This value should not be blank.';

    public static function brokenClauses(): array
    {
        return ['hasIsTrueForTheKnownIdAndFalseForAnUnknownOne'];
    }

    protected function createTranslator(): TranslatorInterface
    {
        return StandaloneTranslator::create();
    }

    protected function createProbe(TranslatorInterface $translator): TranslationProbeInterface
    {
        return new class implements TranslationProbeInterface {
            public function has(string $id, ?string $domain = null, ?string $locale = null): bool
            {
                return true;
            }
        };
    }

    protected function knownId(): array
    {
        return ['id' => self::ID, 'domain' => 'validators', 'text' => self::ID];
    }
}
