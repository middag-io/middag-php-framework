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

/**
 * The library describes the page, and the browser draws it. So `draw` and `read`
 * have no answer here, and an address has one only when the library refuses it
 * before the page leaves. A null is what the browser decides.
 */
final readonly class ScreensAdapter
{
    public function __construct(private TemporaryProject $project) {}

    /**
     * @param array<string, mixed> $step
     *
     * @return array<string, mixed>
     */
    public function draw(array $step): array
    {
        return ['does' => null];
    }

    /**
     * @param array<string, mixed> $step
     *
     * @return array<string, mixed>
     */
    public function read(array $step): array
    {
        return ['shows' => null];
    }

    /**
     * The page of a first visit, where the text is inside the HTML.
     *
     * @param array<string, mixed> $step
     *
     * @return array<string, mixed>
     */
    public function write(array $step): array
    {
        PageController::$typed = $step['text'];
        $html = (string) Applications::start(
            projectDir: $this->project->directory,
            debug: false,
            authenticator: NoAuthenticator::None,
            accessDefault: AccessDefault::Public,
            environment: 'test',
            trustedHosts: ['^localhost$'],
            rateLimit: null,
            inertia: new InertiaConfiguration(),
        )->handle(Request::create('/record'))->getContent();

        if (preg_match('~<script type="application/json" data-page="app">(.*?)</script>~s', $html, $match) !== 1) {
            throw new RuntimeException("The page has no data: {$html}");
        }

        $page = json_decode($match[1], true, 512, JSON_THROW_ON_ERROR);

        return [
            'runs' => str_contains($html, '<img'),
            'reads' => $page['props']['contract']['layout']['regions']['content'][0]['data']['sections'][0]['fields'][0]['value'],
        ];
    }

    /**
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

        return ['opens' => null];
    }
}
