<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Cases\Access\App\src;

use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\Event\ResponseEvent;

/**
 * The rule of an application that asks for every answer to be kept on the way, the
 * errors too. Symfony writes `private` in an answer that says nothing, so without
 * this no case would tell what the library does.
 */
final class KeepsEverything
{
    #[AsEventListener]
    public function __invoke(ResponseEvent $event): void
    {
        $event->getResponse()->setPublic()->setMaxAge(600);
    }
}
