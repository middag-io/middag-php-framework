<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Privacy\Fixture;

use Middag\Framework\Privacy\Contract\PersonalMessageInterface;
use RuntimeException;

/**
 * A message about one student, as a teacher sends it.
 *
 * @internal
 */
final readonly class GradeMessage implements PersonalMessageInterface
{
    /**
     * @param array<string, mixed> $more
     */
    public function __construct(public int|string|null $student, public string $course, public array $more = []) {}

    public function personId(): int|string|null
    {
        return $this->student === 'broken' ? throw new RuntimeException('No id.') : $this->student;
    }

    public function fieldsLeftOut(): array
    {
        return ['colleague', 'absent'];
    }

    public function toPayload(): array
    {
        return ['student' => $this->student, 'course' => $this->course] + $this->more;
    }

    public static function fromPayload(array $payload): static
    {
        return new self($payload['student'], $payload['course'], array_diff_key($payload, ['student' => 0, 'course' => 0]));
    }
}
