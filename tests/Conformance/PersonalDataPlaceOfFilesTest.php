<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Conformance;

use Middag\Framework\Filesystem\LocalFilesystem;
use Middag\Framework\Privacy\Conformance\PersonalDataPlaceConformanceTestCase;
use Middag\Framework\Privacy\Contract\PersonalDataPlaceInterface;
use Middag\Framework\Tests\Privacy\Fixture\PhotoFolder;
use Symfony\Component\Filesystem\Filesystem;

/**
 * The personal data kit run against a folder of files, whose export hands each
 * file open.
 *
 * @internal
 */
final class PersonalDataPlaceOfFilesTest extends PersonalDataPlaceConformanceTestCase
{
    private string $root;

    private PhotoFolder $folder;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/middag-photos-' . bin2hex(random_bytes(6));
        mkdir($this->root);
        $this->folder = new PhotoFolder(new LocalFilesystem($this->root));
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->root);
    }

    protected function createPlace(): PersonalDataPlaceInterface
    {
        return $this->folder;
    }

    protected function person(): int
    {
        return 7;
    }

    protected function anotherPerson(): int
    {
        return 8;
    }

    protected function personWithNoData(): int
    {
        return 9;
    }

    protected function store(int|string $person): string
    {
        return $this->folder->add($person);
    }
}
