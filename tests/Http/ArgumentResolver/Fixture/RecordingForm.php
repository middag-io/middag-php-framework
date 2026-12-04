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

use Middag\Ui\Form\Contract\FormInterface;
use Middag\Ui\Form\FormState;

/**
 * A form that records how the resolver drove it.
 */
final class RecordingForm implements FormInterface
{
    /** @var null|array<string, mixed> */
    public ?array $hydrated = null;

    public bool $validated = false;

    public function schema(): array
    {
        return [];
    }

    public function hydrate(array $input): void
    {
        $this->hydrated = $input;
    }

    public function validate(): void
    {
        $this->validated = true;
    }

    public function isSubmittedAndValid(): bool
    {
        return $this->validated;
    }

    public function validated(): array
    {
        return $this->hydrated ?? [];
    }

    public function errors(): array
    {
        return [];
    }

    public function state(): FormState
    {
        return new FormState();
    }
}
