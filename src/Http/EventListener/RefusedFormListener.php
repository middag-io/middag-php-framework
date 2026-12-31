<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Http\EventListener;

use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Answers 413 to a form that PHP refused for its size (`post_max_size`).
 *
 * PHP then gives no field and no file, and the action goes on: without this the
 * person reads that the CSRF token or a required field is missing. So it runs on
 * `kernel.request`, before the access gate asks for the token, and after the
 * router (32), so a route that does not exist is still a 404.
 *
 * Only a form is refused by PHP. A body of JSON over the same limit arrives whole, and
 * is read as any other: measured with PHP-FPM and Apache, in PHP 8.5.14 and 8.6.1. The
 * built-in server of PHP 8.6 answers 413 by itself, to any body.
 *
 * @internal
 */
final readonly class RefusedFormListener
{
    /**
     * @param null|int $limit in bytes, 0 for none; null for the one of PHP
     */
    public function __construct(private ?int $limit = null) {}

    #[AsEventListener(event: KernelEvents::REQUEST, priority: 24)]
    public function onRequest(RequestEvent $event): void
    {
        if ($event->isMainRequest() && $this->wasRefused($event->getRequest())) {
            throw new HttpException(413, 'The form is larger than the server accepts.');
        }
    }

    private function wasRefused(Request $request): bool
    {
        if ($request->getContentTypeFormat() !== 'form' || $request->request->count() > 0 || $request->files->count() > 0) {
            return false;
        }

        $limit = $this->limit ?? ini_parse_quantity((string) \ini_get('post_max_size'));

        return $limit > 0 && (int) $request->headers->get('Content-Length') > $limit;
    }
}
