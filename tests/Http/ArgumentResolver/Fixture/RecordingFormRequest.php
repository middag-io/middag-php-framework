<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Http\ArgumentResolver\Fixture;

use Middag\Framework\Exception\MiddagValidationException;
use Middag\Framework\Http\Contract\FormRequestInterface;
use Symfony\Component\HttpFoundation\Request;

/**
 * A form request with a constructor dependency, built as a service.
 */
final class RecordingFormRequest implements FormRequestInterface
{
    public ?Request $request = null;

    public bool $validated = false;

    public function __construct(
        public readonly Greeter $greeter,
    ) {}

    public function initialize(Request $request): void
    {
        $this->request = $request;
    }

    public function validate(): void
    {
        if ($this->request?->query->get('invalid') === '1') {
            throw new MiddagValidationException('Validation failed', ['title' => 'required']);
        }

        $this->validated = true;
    }
}
