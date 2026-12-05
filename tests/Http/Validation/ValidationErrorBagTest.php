<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Http\Validation;

use Middag\Framework\Http\Session\FlashedErrors;
use Middag\Framework\Http\Validation\ValidationErrorBag;
use Middag\Framework\Http\ValidationErrorSerializer;
use Middag\Framework\Tests\Http\Fixture\SerializerParityController;
use Middag\Framework\Tests\Http\Session\Fixture\AttachSessionListener;
use Middag\Framework\Tests\Http\Support\KernelHarness;
use Middag\Framework\Translation\MessageWithDefault;
use Middag\Framework\Translation\Resolver\ViolationKeyMap;
use Middag\Ui\Form\FormErrors;
use Nyholm\Psr7\ServerRequest;
use Nyholm\Psr7\Stream;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Validation;

/**
 * One error shape (FW-019, FW-003): the 422 body of a JSON client and the errors
 * stored for an Inertia client (flash and a 303 back) carry the same messages,
 * because both come from the one `ValidationErrorBag` map. The `params` of a
 * message are name-keyed with no delimiter, as the ui `FieldMessage` says.
 *
 * @internal
 */
#[CoversClass(ValidationErrorBag::class)]
final class ValidationErrorBagTest extends TestCase
{
    private const array INVALID = ['title' => '', 'tags' => ['ok', '']];

    #[Test]
    public function the422BodyAndTheStoredErrorsHaveTheSameMessages(): void
    {
        $body = $this->jsonBodyErrors();
        $stored = $this->storedErrors();

        self::assertSame(['title', 'tags.1'], array_keys($body));
        self::assertSame($body, $stored);
    }

    #[Test]
    public function oneErrorMapGivesBothShapesTheSameMessages(): void
    {
        $violations = Validation::createValidator()->validate(
            ['name' => '', 'bio' => str_repeat('x', 9)],
            new Assert\Collection(['name' => new Assert\NotBlank(), 'bio' => new Assert\Length(max: 5)]),
        );
        $errors = (new ValidationErrorBag(new ViolationKeyMap()))->fromViolations($violations);
        $serializer = ValidationErrorSerializer::standalone();

        $body = $serializer->serialize($errors);
        $stored = json_decode(json_encode($serializer->formErrors($errors), JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(['name', 'bio'], array_keys($body));
        self::assertSame($body, $stored);
    }

    #[Test]
    public function theParamsAreNameKeyedWithoutDelimiters(): void
    {
        $violations = Validation::createValidator()->validate(
            ['bio' => 'toolong'],
            new Assert\Collection(['bio' => new Assert\Length(max: 3)]),
        );

        $message = (new ValidationErrorBag(new ViolationKeyMap()))->fromViolations($violations)['bio'];

        self::assertInstanceOf(MessageWithDefault::class, $message);
        self::assertSame('3', (string) $message->params['limit']);
        foreach (array_keys($message->params) as $name) {
            self::assertDoesNotMatchRegularExpression('/[{}%\s]/', (string) $name, 'a param name carries no delimiter');
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function jsonBodyErrors(): array
    {
        $request = (new ServerRequest('POST', '/tickets'))
            ->withHeader('Accept', 'application/json')
            ->withHeader('Content-Type', 'application/json')
            ->withBody(Stream::create(json_encode(self::INVALID, JSON_THROW_ON_ERROR)));

        $response = $this->harness(new Session(new MockArraySessionStorage()))->handle($request);

        self::assertSame(422, $response->getStatusCode());

        $body = json_decode((string) $response->getBody(), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($body);
        self::assertSame('validation_failed', $body['error']);
        self::assertIsArray($body['errors']);

        return $body['errors'];
    }

    /**
     * @return array<string, mixed>
     */
    private function storedErrors(): array
    {
        $session = new Session(new MockArraySessionStorage());

        $request = (new ServerRequest('POST', '/tickets'))
            ->withHeader('Referer', '/tickets/new')
            ->withHeader('Content-Type', 'application/json')
            ->withHeader('X-Inertia', 'true')
            ->withBody(Stream::create(json_encode(self::INVALID, JSON_THROW_ON_ERROR)));

        $response = $this->harness($session)->handle($request);

        self::assertSame(303, $response->getStatusCode());

        $stored = (new FlashedErrors($session))->pull();
        self::assertInstanceOf(FormErrors::class, $stored);

        $decoded = json_decode(json_encode($stored, JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);

        return $decoded;
    }

    private function harness(Session $session): KernelHarness
    {
        return KernelHarness::create()
            ->service('test.attach_session', new AttachSessionListener($session))
            ->configure(static fn (ContainerBuilder $container) => AttachSessionListener::tag($container, 'test.attach_session'))
            ->controller(SerializerParityController::class)
            ->route('store', '/tickets', [SerializerParityController::class, 'store'], ['POST']);
    }
}
