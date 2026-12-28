<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Http\Response;

use Middag\Framework\Filesystem\Contract\FilesystemInterface;
use Middag\Framework\Filesystem\Contract\OpenFileInterface;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The answer that gives a file which somebody sent, and never as a page of the
 * application.
 *
 * ```php
 * return FileResponse::download($files->open($path), $row->name);
 * ```
 *
 * {@see self::download()} orders the browser to save the file.
 * {@see self::picture()} lets it open in the page when its content is a PNG, a
 * JPEG, a GIF or a WebP, and is a download for anything else: a drawing in SVG,
 * and a page with the name of a picture, may hold a program.
 *
 * Both say that the browser must not guess the type and that no cache keeps the
 * file. The name goes in the form of RFC 6266, with accents and with no line
 * break and no folder. The content leaves in pieces and the file is closed at the
 * end, so the memory does not grow with it.
 *
 * It does not check who asks: the route does, before {@see FilesystemInterface::open()}.
 *
 * @api
 */
final class FileResponse extends StreamedResponse
{
    /** The types that open in the page, as the content says them. */
    private const array PICTURES = [\IMAGETYPE_PNG, \IMAGETYPE_JPEG, \IMAGETYPE_GIF, \IMAGETYPE_WEBP];

    public static function download(OpenFileInterface $file, string $name): self
    {
        return self::of($file, $file->pieces(), $name, null);
    }

    /**
     * For a picture that the page shows, such as `<img src>`.
     */
    public static function picture(OpenFileInterface $file, string $name): self
    {
        // Read once: a store may allow only one reading.
        $pieces = (static fn () => yield from $file->pieces())();

        if (!$pieces->valid()) {
            return self::of($file, [], $name, null);
        }

        $size = @getimagesizefromstring($pieces->current());

        return self::of($file, $pieces, $name, false !== $size && \in_array($size[2], self::PICTURES, true) ? $size['mime'] : null);
    }

    /**
     * @param iterable<string> $pieces
     * @param null|string      $picture the type of a picture that opens in the page; null is a download
     */
    private static function of(OpenFileInterface $file, iterable $pieces, string $name, ?string $picture): self
    {
        $response = new self(static function () use ($file, $pieces): void {
            try {
                foreach ($pieces as $piece) {
                    echo $piece;
                    @ob_flush();
                    flush();
                }
            } finally {
                $file->close();
            }
        });

        $name = self::name($name);
        $response->headers->add([
            'Content-Type' => $picture ?? 'application/octet-stream',
            'Content-Length' => (string) $file->size(),
            'Content-Disposition' => HeaderUtils::makeDisposition(
                null === $picture ? HeaderUtils::DISPOSITION_ATTACHMENT : HeaderUtils::DISPOSITION_INLINE,
                $name,
                (string) preg_replace('/[^\x20-\x7e]|%/u', '_', $name),
            ),
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store',
        ]);

        return $response;
    }

    /**
     * The name with no character of control, no mark that changes the direction
     * of the text, and no folder.
     */
    private static function name(string $name): string
    {
        $name = (string) preg_replace('/[\p{Cc}\p{Cf}\p{Zl}\p{Zp}]/u', '', mb_scrub($name, 'UTF-8'));
        $name = trim(str_replace(['/', '\\', '"'], '-', $name));

        return '' === trim($name, '.') ? 'file' : $name;
    }
}
