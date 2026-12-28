<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Form;

use InvalidArgumentException;
use Middag\Framework\Form\ChoiceContext;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[CoversClass(ChoiceContext::class)]
final class ChoiceContextTest extends TestCase
{
    #[Test]
    public function carriesTheFieldTheScopeAndWhatIsSaved(): void
    {
        $context = new ChoiceContext('teacher', ['school' => 3], [10, 11]);

        $this->assertSame('teacher', $context->field);
        $this->assertSame(['school' => 3], $context->scope);
        $this->assertSame([10, 11], $context->saved);
    }

    #[Test]
    public function aContextNamesTheFieldThatAsks(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new ChoiceContext('');
    }
}
