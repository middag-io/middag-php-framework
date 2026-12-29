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

use LogicException;
use Middag\Framework\Cache\CacheBindings;
use Middag\Framework\Logging\LogTrace;
use Psr\Log\LoggerInterface;
use ReflectionClass;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\Translation\Loader\XliffFileLoader;
use Symfony\Component\Translation\Translator;
use Symfony\Component\Validator\Validation;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Builds and binds the standalone translator (FW-023): Symfony's `Translator`
 * with the locale `en`, fallback locales `['en']`, an `XliffFileLoader` under
 * the `xlf` format and one resource per `validators.<locale>.xlf` file of
 * symfony/validator, in the domain `validators`. In a container, it says in the
 * log each text that has no translation, once in the process. Applications add their own
 * resources with a definition or a module's `build()`.
 *
 * @api
 */
final class StandaloneTranslator
{
    public const string DEFAULT_LOCALE = 'en';

    public const string VALIDATORS_DOMAIN = 'validators';

    public static function create(string $locale = self::DEFAULT_LOCALE): TellingTranslator
    {
        $translator = new TellingTranslator($locale);
        $translator->setFallbackLocales([self::DEFAULT_LOCALE]);
        $translator->addLoader('xlf', new XliffFileLoader());

        foreach (self::validatorResources() as $resourceLocale => $file) {
            $translator->addResource('xlf', $file, $resourceLocale, self::VALIDATORS_DOMAIN);
        }

        return $translator;
    }

    public static function probe(Translator $translator): CatalogueTranslationProbe
    {
        return new CatalogueTranslationProbe($translator);
    }

    /**
     * The framework default binding: the Contracts translator and the probe,
     * unless a host bound them already.
     *
     * @internal
     */
    public static function register(ContainerBuilder $container): void
    {
        if (!$container->has(TranslatorInterface::class)) {
            $container->register(Translator::class, Translator::class)
                ->setFactory([self::class, 'create']);
            $container->setAlias(TranslatorInterface::class, Translator::class);

            if (!$container->has(TranslationProbeInterface::class)) {
                $container->register(CatalogueTranslationProbe::class, CatalogueTranslationProbe::class)
                    ->setArguments([new Reference(Translator::class)]);
                $container->setAlias(TranslationProbeInterface::class, CatalogueTranslationProbe::class);
            }
        }

        // Also the one that an application registers to add its own files.
        foreach ($container->getDefinitions() as $definition) {
            if ($definition->getFactory() === [self::class, 'create']) {
                self::registerMissingTexts($container);
                $definition->addMethodCall('tellTo', [new Reference(MissingTexts::class)]);
            }
        }
    }

    /**
     * @internal
     */
    public static function registerMissingTexts(ContainerBuilder $container): void
    {
        if (!$container->has(MissingTexts::class)) {
            if (!$container->hasParameter(LogTrace::VERSION_PARAMETER)) {
                $container->setParameter(LogTrace::VERSION_PARAMETER, LogTrace::UNKNOWN);
            }

            $container->register(MissingTexts::class, MissingTexts::class)
                ->setArguments([
                    new Reference(LoggerInterface::class, ContainerInterface::NULL_ON_INVALID_REFERENCE),
                    new Reference(CacheBindings::SERVICE_ID, ContainerInterface::NULL_ON_INVALID_REFERENCE),
                    '%' . LogTrace::VERSION_PARAMETER . '%',
                ])
                ->addTag('kernel.reset', ['method' => 'reset']);
        }
    }

    /**
     * @return array<string, string> locale => absolute path
     */
    private static function validatorResources(): array
    {
        $file = (new ReflectionClass(Validation::class))->getFileName();

        if (false === $file) {
            throw new LogicException('Cannot locate symfony/validator.');
        }

        $files = glob(dirname($file) . '/Resources/translations/validators.*.xlf');
        $resources = [];

        foreach (false === $files ? [] : $files as $path) {
            // validators.<locale>.xlf, e.g. validators.pt_BR.xlf
            $resources[substr(basename($path, '.xlf'), strlen('validators.'))] = $path;
        }

        return $resources;
    }
}
