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

use Middag\Framework\Filesystem\LocalFilesystem;
use Middag\Framework\Privacy\Contract\PersonalDataPlaceInterface;
use Middag\Framework\Privacy\PlaceErasure;

/**
 * A folder of files as a place: an index says which photo is of whom, and the
 * export hands each file open.
 *
 * @internal
 */
final class PhotoFolder implements PersonalDataPlaceInterface
{
    /** @var array<string, int|string> path => person */
    private array $owners = [];

    public function __construct(private readonly LocalFilesystem $files) {}

    public static function name(): string
    {
        return 'profile.photos';
    }

    public function add(int|string $person): string
    {
        $path = 'photos/' . bin2hex(random_bytes(8)) . '.txt';
        $this->files->write($path, 'photo');
        $this->owners[$path] = $person;

        return $path;
    }

    public function export(int|string $person): iterable
    {
        foreach (array_keys($this->owners, $person, true) as $path) {
            yield ['name' => $path, 'content' => $this->files->open($path)];
        }
    }

    public function erase(int|string $person): PlaceErasure
    {
        $paths = array_keys($this->owners, $person, true);

        foreach ($paths as $path) {
            $this->files->delete($path);
            unset($this->owners[$path]);
        }

        return PlaceErasure::of(erased: count($paths));
    }
}
