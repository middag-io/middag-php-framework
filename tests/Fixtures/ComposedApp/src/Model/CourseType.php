<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Fixtures\ComposedApp\src\Model;

use Middag\Framework\Persistence\Contract\EntityTypeInterface;

/**
 * An entity type written as a class.
 *
 * @internal
 */
final class CourseType implements EntityTypeInterface
{
    public function getKey(): string
    {
        return 'course';
    }

    public function getEntityClass(): string
    {
        return self::class;
    }

    public function getLabel(): string
    {
        return 'Course';
    }
}
