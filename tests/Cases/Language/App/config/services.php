<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

use Middag\Framework\Shared\Contract\InputTimeZoneProviderInterface;
use Middag\Framework\Tests\Cases\Language\App\src\ChosenZone;
use Middag\Framework\Translation\CatalogueTranslationProbe;
use Middag\Framework\Translation\StandaloneTranslator;
use Middag\Framework\Translation\TranslationProbeInterface;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\Translation\Loader\PhpFileLoader;
use Symfony\Component\Translation\Translator;
use Symfony\Contracts\Translation\TranslatorInterface;

use function Symfony\Component\DependencyInjection\Loader\Configurator\inline_service;
use function Symfony\Component\DependencyInjection\Loader\Configurator\service;

// The translator of the library, with the files of this application.
return static function (ContainerConfigurator $container): void {
    $services = $container->services();
    $translator = $services->set(Translator::class)
        ->factory([StandaloneTranslator::class, 'create'])
        ->call('addLoader', ['php', inline_service(PhpFileLoader::class)]);

    foreach (glob(__DIR__ . '/../translations/*.php') ?: [] as $file) {
        [$domain, $locale] = explode('.', basename($file));
        $translator->call('addResource', ['php', $file, $locale, $domain]);
    }

    $services->alias(TranslatorInterface::class, Translator::class);
    $services->set(CatalogueTranslationProbe::class)->args([service(Translator::class)]);
    $services->alias(TranslationProbeInterface::class, CatalogueTranslationProbe::class);

    if (ChosenZone::$name !== null) {
        $services->set(ChosenZone::class);
        $services->alias(InputTimeZoneProviderInterface::class, ChosenZone::class);
    }
};
