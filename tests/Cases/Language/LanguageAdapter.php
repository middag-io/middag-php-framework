<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Cases\Language;

use DateTimeZone;
use Middag\Framework\Http\Security\AccessDefault;
use Middag\Framework\Runtime\NoAuthenticator;
use Middag\Framework\Shared\Date\IsoDateParser;
use Middag\Framework\Tests\Cases\Applications;
use Middag\Framework\Tests\Cases\Language\App\src\ChosenZone;
use Middag\Framework\Tests\Cases\Language\App\src\LabelForm;
use Middag\Framework\Tests\Cases\Language\App\src\Services;
use Middag\Framework\Tests\Cases\TemporaryProject;
use Middag\Ui\Shared\Enum\RenderTarget;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Tester\ApplicationTester;

/**
 * Writes the texts of the cases in files of a standalone application, and asks
 * the library for them. A text with one form and many is written as ICU does.
 *
 * Two ways in: the translator that a service of the application receives, and the
 * label of a field, which the library translates when it draws the form.
 */
final class LanguageAdapter
{
    public const string SERVICE = 'service';

    public const string LABEL = 'label';

    private readonly Told $told;

    private ?Services $services = null;

    /** @param array<string, mixed> $suite */
    public function __construct(private readonly array $suite, private readonly string $path, private readonly TemporaryProject $project)
    {
        $this->told = new Told();
        mkdir($project->directory . '/translations');

        foreach ($suite['texts'] as $language => $texts) {
            // Inside the forms of a plural, ICU writes its number as `#`.
            $texts = array_map(static fn (array|string $text): string => is_array($text) ? str_replace('{n}', '#', "{n, plural, one {{$text['one']}} other {{$text['other']}}}") : $text, $texts);
            file_put_contents("{$project->directory}/translations/messages+intl-icu." . self::locale($language) . '.php', '<?php return ' . var_export($texts, true) . ';');
        }
    }

    /**
     * @param array<string, mixed> $step
     *
     * @return array<string, mixed>
     */
    public function text(array $step): array
    {
        $this->services ??= $this->servicesOf($this->project);
        $locale = self::locale($step['language']);

        if ($this->path === self::SERVICE) {
            $text = $this->services->translator->trans($step['key'], $step['values'] ?? [], locale: $locale);
        } else {
            LabelForm::$key = $step['key'];
            $this->services->translator->setLocale($locale);
            $page = json_encode($this->services->renderers->get(RenderTarget::Props)->render($this->services->form), JSON_THROW_ON_ERROR);
            $text = json_decode($page, true, 512, JSON_THROW_ON_ERROR)['props']['schema'][0]['props']['label'];
        }

        return ['text' => $text, 'told' => $this->told->texts, 'error' => null];
    }

    /**
     * The command that stops a publication.
     *
     * @param array<string, mixed> $step
     *
     * @return array<string, mixed>
     */
    public function compare(array $step): array
    {
        $console = new ApplicationTester($this->console($this->project));
        $console->run(['command' => 'middag:translations:compare', 'folder' => $this->project->directory . '/translations', '--reference' => $this->suite['reference'], '--format' => 'json']);
        $languages = array_column(json_decode($console->getDisplay(), true, 512, JSON_THROW_ON_ERROR)['different'], null, 'language');

        return $languages[self::locale($step['language'])] ?? [];
    }

    /**
     * The instant goes to the screen as it is, and the browser writes the day.
     *
     * @param array<string, mixed> $step
     *
     * @return array<string, mixed>
     */
    public function day(array $step): array
    {
        return ['day' => null];
    }

    /**
     * With no host, nobody turns a zone on but the application.
     *
     * @param array<string, mixed> $step
     *
     * @return array<string, mixed>
     */
    public function typed(array $step): array
    {
        ChosenZone::$name = $step['chosen'] ?? null;
        $project = TemporaryProject::from(__DIR__ . '/App');

        try {
            $instant = (new IsoDateParser($this->servicesOf($project)->zone))->parseFormInput($step['text']);
        } finally {
            $project->remove();
            ChosenZone::$name = null;
        }

        return ['at' => $instant?->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z')];
    }

    private function servicesOf(TemporaryProject $project): Services
    {
        (new ApplicationTester($this->console($project)))->run(['command' => 'services']);

        return Services::$received;
    }

    private function console(TemporaryProject $project): Application
    {
        $console = Applications::start(
            projectDir: $project->directory,
            debug: false,
            authenticator: NoAuthenticator::None,
            accessDefault: AccessDefault::Public,
            environment: 'test',
            trustedHosts: ['^localhost$'],
            logger: $this->told,
            rateLimit: null,
        )->console();
        $console->setAutoExit(false);

        return $console;
    }

    private static function locale(string $language): string
    {
        return str_replace('-', '_', $language);
    }
}
