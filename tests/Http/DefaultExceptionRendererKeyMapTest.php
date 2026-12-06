<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Http;

use Middag\Framework\Http\Contract\ExceptionRendererInterface;
use Middag\Framework\Http\DefaultExceptionRenderer;
use Middag\Framework\Http\HttpKernelFactory;
use Middag\Framework\Http\ValidationErrorSerializer;
use Middag\Framework\Translation\Resolver\ViolationKeyMap;
use Middag\Framework\Translation\TranslationProbeInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\Validator\Constraints\NotBlank;
use Symfony\Component\Validator\ConstraintViolation;
use Symfony\Component\Validator\ConstraintViolationList;
use Symfony\Component\Validator\Exception\ValidationFailedException;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The renderer turns a Symfony violation list into problem `violations` with
 * the container's key map, so a host that binds its own map gets its own keys
 * translated in the 422 body.
 *
 * @internal
 */
#[CoversClass(DefaultExceptionRenderer::class)]
final class DefaultExceptionRendererKeyMapTest extends TestCase
{
    #[Test]
    public function theHostKeyMapNamesTheTranslatedViolationTitle(): void
    {
        $keyMap = new ViolationKeyMap([NotBlank::IS_BLANK_ERROR => 'host.required']);
        $renderer = new DefaultExceptionRenderer(false, new ValidationErrorSerializer($this->translator()), $keyMap);

        $violations = new ConstraintViolationList([
            new ConstraintViolation('This value should not be blank.', 'This value should not be blank.', [], null, 'title', '', null, NotBlank::IS_BLANK_ERROR, new NotBlank()),
        ]);
        $failure = new HttpException(422, 'Unprocessable', new ValidationFailedException(null, $violations));

        $request = Request::create('/x', 'POST', server: ['HTTP_ACCEPT' => DefaultExceptionRenderer::PROBLEM_JSON]);
        $response = $renderer->render($failure, $request, 422, 'validation_failed', 'Unprocessable', true);

        /** @var array{violations: list<array{propertyPath: string, title: string}>} $problem */
        $problem = json_decode((string) $response->getContent(), true, flags: JSON_THROW_ON_ERROR);

        self::assertSame([['propertyPath' => 'title', 'title' => 'The host requires this field.']], $problem['violations']);
    }

    #[Test]
    public function theFactoryWiresTheContainerKeyMapIntoTheRenderer(): void
    {
        $container = new ContainerBuilder();
        HttpKernelFactory::register($container);

        $arguments = $container->getDefinition(ExceptionRendererInterface::class)->getArguments();
        $references = array_values(array_filter($arguments, static fn (mixed $argument): bool => $argument instanceof Reference));

        self::assertContains(ViolationKeyMap::class, array_map(static fn (Reference $reference): string => (string) $reference, $references));
    }

    private function translator(): TranslatorInterface
    {
        return new class implements TranslatorInterface, TranslationProbeInterface {
            private const array CATALOGUE = ['validation.host.required' => 'The host requires this field.'];

            public function has(string $id, ?string $domain = null, ?string $locale = null): bool
            {
                return isset(self::CATALOGUE[$id]);
            }

            public function trans(string $id, array $parameters = [], ?string $domain = null, ?string $locale = null): string
            {
                return self::CATALOGUE[$id] ?? $id;
            }

            public function getLocale(): string
            {
                return 'en';
            }
        };
    }
}
