<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Cases\Forms;

use LogicException;
use Middag\Framework\Form\FieldFactory;
use Middag\Framework\Http\Security\AccessDefault;
use Middag\Framework\Runtime\NoAuthenticator;
use Middag\Framework\Tests\Cases\Applications;
use Middag\Framework\Tests\Cases\Forms\App\src\World;
use Middag\Framework\Tests\Cases\RunningApplication;
use Middag\Framework\Tests\Cases\TemporaryProject;
use Middag\Ui\Condition\Condition;
use Middag\Ui\Form\Contract\FieldInterface;
use Middag\Ui\Shared\Enum\ConditionOperator;
use Symfony\Component\HttpFoundation\Request;

/**
 * Sends the form of a step to a standalone application, and answers with what
 * the form of the library says of itself: if it is valid, its errors, what the
 * code would save and what the page shows again.
 */
final class FormsAdapter
{
    private ?RunningApplication $application = null;

    /** @param array<string, mixed> $suite */
    public function __construct(private readonly array $suite, private readonly TemporaryProject $project) {}

    /**
     * @param array<string, mixed> $step
     *
     * @return array<string, mixed>
     */
    public function submit(array $step): array
    {
        World::$courses = $this->suite['world']['courses'];
        World::$customer = $step['customer'] ?? 'none';
        $fields = array_keys($this->suite['world']['forms'][$step['form']]);
        $answer = $this->send(Request::create("/{$step['form']}", 'POST', $step['values']));
        sort($answer['errors']);

        return [
            'ok' => $answer['ok'],
            'errors' => $answer['errors'],
            'values' => self::inOrder($fields, $answer['values']),
            'cleared' => $answer['cleared'],
            'kept' => array_map(self::asThePageSendsIt(...), self::inOrder($fields, $answer['page']['props']['values'])),
        ];
    }

    /**
     * The condition shows a second field, and the form says if a value sent for it
     * arrives. The values come in JSON, so that each one has the type of the case.
     *
     * @param array<string, mixed> $step
     *
     * @return array<string, mixed>
     */
    public function condition(array $step): array
    {
        $operator = ConditionOperator::tryFrom($step['is']);

        if (!$operator instanceof ConditionOperator) {
            // The list is an enum: a condition with another operator cannot be written.
            return ['holds' => false];
        }

        World::$condition = new Condition($step['field'], $operator, $step['value']);
        World::$read = self::fieldFor($step['field'], $step['values'][$step['field']] ?? null);
        $body = json_encode($step['values'] + ['shown' => 'sent'], JSON_THROW_ON_ERROR);
        $answer = $this->send(Request::create('/condition', 'POST', server: ['CONTENT_TYPE' => 'application/json'], content: $body));

        return ['holds' => array_key_exists('shown', $answer['values'])];
    }

    /** The field whose value has the type of the case. Nothing is what a number that nobody filled in holds. */
    private static function fieldFor(string $name, mixed $value): FieldInterface
    {
        $field = match (true) {
            is_bool($value) => FieldFactory::checkbox($name),
            is_array($value) => FieldFactory::multiselect($name),
            is_string($value) && $name !== 'age' => FieldFactory::text($name),
            default => $name === 'kind' ? FieldFactory::text($name) : FieldFactory::integer($name),
        };

        return $field->label(ucfirst($name));
    }

    /** @return array<string, mixed> */
    private function send(Request $request): array
    {
        $this->application ??= Applications::start(
            projectDir: $this->project->directory,
            debug: false,
            authenticator: NoAuthenticator::None,
            accessDefault: AccessDefault::Public,
            environment: 'test',
            trustedHosts: ['^localhost$'],
            rateLimit: null,
        );
        $response = $this->application->handle($request);
        $this->application->terminate($request, $response);

        if ($response->getStatusCode() !== 200) {
            throw new LogicException("The form did not answer: {$response->getStatusCode()} {$response->getContent()}");
        }

        return json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);
    }

    /** In a page everything is text: a box that is ticked sends "1", and a field with nothing sends an empty text. */
    private static function asThePageSendsIt(mixed $value): mixed
    {
        return match ($value) {
            true => '1',
            null => '',
            default => $value,
        };
    }

    /**
     * The order of the fields is not part of the answer.
     *
     * @param list<string>         $fields
     * @param array<string, mixed> $values
     *
     * @return array<string, mixed>
     */
    private static function inOrder(array $fields, array $values): array
    {
        return array_replace(array_intersect_key(array_flip($fields), $values), $values);
    }
}
