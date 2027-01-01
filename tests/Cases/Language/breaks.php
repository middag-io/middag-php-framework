<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

$source = 'src';

return [
    'the log says the same text again' => [
        ["{$source}/Translation/MissingTexts.php", '$this->told[$locale][$mark] = true;', ''],
    ],
    'the values of two languages are not compared' => [
        ["{$source}/Translation/CatalogueComparison.php", 'if (self::valuesOf($text) !== self::valuesOf($texts[$key])', 'if (false'],
    ],
    // The translator is of Symfony, and the library chooses it.
    'another translator is made, which writes no value' => [
        'by' => ['l04', 'l05', 'l06', 'l07'],
        ["{$source}/Translation/StandaloneTranslator.php", 'new TellingTranslator($locale)', 'new \Symfony\Component\Translation\Translator($locale, new class implements \Symfony\Component\Translation\Formatter\MessageFormatterInterface { public function format(string $message, string $locale, array $parameters = []): string { return $message; } })'],
    ],
    'the zone of the application is not read' => [
        ["{$source}/Shared/Date/IsoDateParser.php", '$this->timeZones = $timeZones ?? new UtcInputTimeZoneProvider();', '$this->timeZones = new UtcInputTimeZoneProvider();'],
    ],
];
