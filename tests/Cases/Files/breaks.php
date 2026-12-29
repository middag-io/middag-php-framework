<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

use Symfony\Component\Mime\MimeTypes;

$library = 'src';
$store = "{$library}/Filesystem/LocalFilesystem.php";

return [
    'a taken path is written over' => [
        [$store, 'return $this->takeFreeName($temporary, $target);', 'return @rename($temporary, $target);'],
    ],
    'what was written is not compared' => [
        'by' => ['f05'],
        [$store, 'return !$this->compareAfterWrite || ', 'return true || '],
    ],
    'the write goes straight into the file' => [
        'by' => ['f02', 'f36'],
        [$store, '$temporary = $this->temporaryBeside($target);' . "\n\n        try {", '$temporary = $target;' . "\n\n        try {"],
    ],
    'the type is the one that the name says' => [
        ["{$library}/Form/Validation/ServerConstraints.php", "'mime' => \$value->getMimeType(), 'name' => \$value->getClientOriginalName()", "'mime' => \\" . MimeTypes::class . '::getDefault()->getMimeTypes(pathinfo($value->getClientOriginalName(), PATHINFO_EXTENSION))[0], \'name\' => $value->getClientOriginalName()'],
    ],
    'the size of a file is not measured' => [
        'by' => ['f01'],
        [$store, "\$state['size']", '0'],
    ],
    'any type of the list is accepted' => [
        'by' => ['f01'],
        ["{$library}/Form/Validation/ServerConstraints.php", 'if ($accept !== [] && !self::accepted($info, $accept)) {', 'if (false) {'],
    ],
    'a file may be kept on the way' => [
        [$library . '/Http/Response/FileResponse.php', "'private, no-store'", "'public, max-age=3600'"],
        'by' => ['f23'],
    ],
    'contents that changed on the way are a failure as any other' => [
        'by' => ['f05'],
        ['src/Filesystem/LocalFilesystem.php', 'throw new ContentsChangedException();', "throw new \\Middag\\Framework\\Exception\\MiddagInfrastructureException('It could not be written.');"],
    ],
];
