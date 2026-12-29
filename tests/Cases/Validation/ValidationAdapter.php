<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Cases\Validation;

use Middag\Framework\Http\Security\AccessDefault;
use Middag\Framework\Runtime\NoAuthenticator;
use Middag\Framework\Tests\Cases\Applications;
use Middag\Framework\Tests\Cases\RunningApplication;
use Middag\Framework\Tests\Cases\TemporaryProject;
use Psr\Log\NullLogger;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Sends the input of a step to a standalone application, and answers with what
 * the code of the application received, or with the errors of the library.
 *
 * What comes in JSON is an object read by `#[MapRequestPayload]`, which asks for the
 * refusal of an unknown field, and what another system sends is one that does not. What comes from a page is a form of the library.
 */
final class ValidationAdapter
{
    /** The keys of the library, and the codes of the cases. */
    private const array CODES = [
        'validation.not_blank' => 'required',
        'validation.not_null' => 'required',
        'validation.invalid_type' => 'wrong_type',
        'validation.type' => 'wrong_type',
        'validation.date' => 'wrong_type',
        'validation.greater_than_or_equal' => 'too_small',
        'validation.less_than_or_equal' => 'too_large',
        'validation.choice' => 'not_allowed',
        'validation.length.too_long' => 'too_long',
        'validation.count.too_many' => 'too_long',
        'validation.unknown_field' => 'unknown_field',
    ];

    private ?RunningApplication $application = null;

    public function __construct(private readonly TemporaryProject $project) {}

    /**
     * @param array<string, mixed> $step
     *
     * @return array<string, mixed>
     */
    public function read(array $step): array
    {
        $response = $step['from'] === 'form'
            ? $this->send(Request::create("/form/{$step['schema']}", 'POST', $step['input']))
            : $this->sendBody("/{$step['from']}/{$step['schema']}", json_encode($step['input'], JSON_THROW_ON_ERROR), 'application/json');

        return $this->told($response, array_filter($step['input'], is_string(...)));
    }

    /**
     * A title with that many letters, in a form where nobody wrote its limit.
     *
     * @param array<string, mixed> $step
     *
     * @return array<string, mixed>
     */
    public function long_text(array $step): array
    {
        return $this->told($this->send(Request::create("/form/{$step['schema']}", 'POST', ['title' => str_repeat('a', $step['length'])])), []);
    }

    /**
     * @param array<string, mixed> $step
     *
     * @return array<string, mixed>
     */
    public function answer(array $step): array
    {
        $response = $this->sendBody('/json/person', $step['body'], $step['type']);

        return ['status' => $response->getStatusCode(), 'code' => self::body($response)['error'] ?? null];
    }

    /**
     * @param array<string, string> $texts the texts that were sent
     *
     * @return array<string, mixed>
     */
    private function told(Response $response, array $texts): array
    {
        $body = self::body($response);
        $errors = [];

        foreach ($body['errors'] ?? [] as $path => $messages) {
            foreach (isset($messages['key']) ? [$messages] : $messages as $message) {
                $errors[] = [$path, self::CODES[$message['key']] ?? $message['key']];
            }
        }

        return [
            'ok' => $response->getStatusCode() === 200,
            'errors' => $errors,
            'value' => $body['value'] ?? null,
            'shows_input' => array_filter($texts, static fn (string $text): bool => str_contains((string) $response->getContent(), $text)) !== [],
        ];
    }

    private function sendBody(string $address, string $body, string $type): Response
    {
        return $this->send(Request::create($address, 'POST', server: ['CONTENT_TYPE' => $type, 'HTTP_ACCEPT' => 'application/json'], content: $body));
    }

    private function send(Request $request): Response
    {
        $this->application ??= Applications::start(
            projectDir: $this->project->directory,
            debug: false,
            authenticator: NoAuthenticator::None,
            accessDefault: AccessDefault::Public,
            environment: 'test',
            trustedHosts: ['^localhost$'],
            logger: new NullLogger(),
            rateLimit: null,
        );
        $response = $this->application->handle($request);
        $this->application->terminate($request, $response);

        return $response;
    }

    /** @return array<string, mixed> */
    private static function body(Response $response): array
    {
        return json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);
    }
}
