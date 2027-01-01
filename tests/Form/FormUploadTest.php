<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Form;

use Middag\Framework\Form\Contract\FormValidatorInterface;
use Middag\Framework\Http\ArgumentResolver\FormValueResolver;
use Middag\Framework\Kernel\FrameworkDefaults;
use Middag\Framework\Tests\Form\Fixture\ProbeUploadForm;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\ControllerMetadata\ArgumentMetadata;

/** @internal */
#[CoversClass(FormValueResolver::class)]
final class FormUploadTest extends TestCase
{
    public function testAnUploadThatBreaksTheLimitsIsRefusedInAnOptionalField(): void
    {
        self::assertFalse($this->submit(false)->isSubmittedAndValid());
    }

    public function testARequiredFileThatWasSentIsAccepted(): void
    {
        $form = $this->submit(true, 1024, '.txt');

        self::assertTrue($form->isSubmittedAndValid(), (string) json_encode($form->errors()));
    }

    private function submit(bool $required, int $limit = 3, string $type = '.pdf'): ProbeUploadForm
    {
        $builder = new ContainerBuilder();
        foreach ((new ReflectionClass(FrameworkDefaults::class))->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
            if ($method->isStatic() && $method->getNumberOfRequiredParameters() === 1) {
                $method->invoke(null, $builder);
            }
        }
        $builder->getAlias(FormValidatorInterface::class)->setPublic(true);
        $builder->compile();
        $form = new ProbeUploadForm($builder->get(FormValidatorInterface::class));
        $form->required = $required;
        $form->limit = $limit;
        $form->type = $type;
        $file = tempnam(sys_get_temp_dir(), 'u');
        file_put_contents($file, 'more than three bytes');
        $request = Request::create('/x', 'POST', [], [], ['doc' => new UploadedFile($file, 'a.txt', 'text/plain', null, true)]);
        (new FormValueResolver(new ServiceLocator([ProbeUploadForm::class => static fn (): ProbeUploadForm => $form])))
            ->resolve($request, new ArgumentMetadata('form', ProbeUploadForm::class, false, false, null));
        unlink($file);

        return $form;
    }
}
