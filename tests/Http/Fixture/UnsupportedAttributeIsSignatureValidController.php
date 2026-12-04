<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Http\Fixture;

use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\IsSignatureValid;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Action carrying a Symfony attribute this kernel has no listener for. The
 * attribute is declared by name and never instantiated, so it loads on any
 * Symfony version.
 *
 * @internal
 */
final class UnsupportedAttributeIsSignatureValidController
{
    #[Route('/unsupported', name: 'unsupported', methods: ['GET'])]
    #[IsSignatureValid]
    public function action(): Response
    {
        return new Response('ok');
    }
}
