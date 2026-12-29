<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Cases\Screens;

use InvalidArgumentException;
use Middag\Framework\Http\Inertia\InertiaConfiguration;
use Middag\Framework\Http\Security\AccessDefault;
use Middag\Framework\Runtime\NoAuthenticator;
use Middag\Framework\Tests\Cases\Applications;
use Middag\Framework\Tests\Cases\Screens\App\src\PageController;
use Middag\Framework\Tests\Cases\TemporaryProject;
use Middag\Ui\Action\ActionTarget;
use RuntimeException;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The library describes the page, and the browser draws it. So `draw` and `read`
 * have no answer here, and an address has one only when the library refuses it
 * before the page leaves. A null is what the browser decides.
 */
final readonly class ScreensAdapter
{
    public function __construct(private TemporaryProject $project) {}

    /**
     * The page of a first visit, where the text is inside the HTML: the one that the
     * library writes, and the one that an application writes with the attribute that
     * the library gives it.
     *
     * @param array<string, mixed> $step
     *
     * @return array<string, mixed>
     */
    public function write(array $step): array
    {
        PageController::$typed = $step['text'];

        $script = $this->pageOf(new InertiaConfiguration(), '~<script type="application/json" data-page="app">(.*?)</script>~s');
        $attribute = $this->pageOf(new InertiaConfiguration(htmlBootstrap: static fn (array $page, string $json, string $attribute): Response => new Response("<div id=\"app\" data-page=\"{$attribute}\"></div>")), '~^<div id="app" data-page="([^"]*)"></div>$~');

        return [
            'runs' => str_contains($script['html'] . $attribute['html'], '<img'),
            'reads' => implode(' | ', array_unique([self::textOf($script['data']), self::textOf(html_entity_decode($attribute['data'], ENT_QUOTES | ENT_HTML5, 'UTF-8'))])),
        ];
    }

    /**
     * The library refuses an address when it writes the page. What it lets through
     * goes to the browser, which decides.
     *
     * @param array<string, mixed> $step
     *
     * @return array<string, mixed>
     */
    public function link(array $step): array
    {
        try {
            ActionTarget::link($step['to']);
        } catch (InvalidArgumentException) {
            return ['opens' => false];
        }

        return ['opens' => 'the browser decides'];
    }

    /** @return array{html: string, data: string} the page, and what its expression finds in it */
    private function pageOf(InertiaConfiguration $inertia, string $data): array
    {
        $html = (string) Applications::start(
            projectDir: $this->project->directory,
            debug: false,
            authenticator: NoAuthenticator::None,
            accessDefault: AccessDefault::Public,
            environment: 'test',
            trustedHosts: ['^localhost$'],
            rateLimit: null,
            inertia: $inertia,
        )->handle(Request::create('/record'))->getContent();

        if (preg_match($data, $html, $match) !== 1) {
            throw new RuntimeException("The page has no data: {$html}");
        }

        return ['html' => $html, 'data' => $match[1]];
    }

    private static function textOf(string $json): string
    {
        return json_decode($json, true, 512, JSON_THROW_ON_ERROR)['props']['contract']['layout']['regions']['content'][0]['data']['sections'][0]['fields'][0]['value'];
    }
}
