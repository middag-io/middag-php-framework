<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Cases\Notice\App\src;

use Middag\Framework\Http\Attribute\Auth;
use Middag\Framework\Http\Attribute\Csrf;
use Middag\Framework\Security\Enum\SignatureEncoding;
use Middag\Framework\Security\HmacSignatureVerifier;
use Psr\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/** As an application writes it: the limit of calls came before, by the framework. */
final class ReceiveController
{
    public const int LARGEST = 1_000_000;

    /** @var array<string, list<string>> the secrets of each sender, by its name */
    public static array $secrets = [];

    public static ?string $effect = null;

    public function __construct(private readonly ClockInterface $clock) {}

    #[Route('/notices/{source}', name: 'notices', methods: ['POST'])]
    #[Auth(login: false)]
    #[Csrf(disabled: true)]
    public function receive(string $source, Request $request): Response
    {
        $body = $request->getContent();

        if (strlen($body) > self::LARGEST) {
            return new Response('', 413);
        }

        if (!$this->isSigned($source, $request, $body)) {
            return new Response('', 401);
        }

        $notice = json_decode($body, true);

        if (!is_array($notice)) {
            return new Response('', 400);
        }

        self::$effect = $notice['value'];

        return new Response('', 200);
    }

    private function isSigned(string $source, Request $request, string $body): bool
    {
        $verifier = new HmacSignatureVerifier(encoding: SignatureEncoding::Base64, clock: $this->clock);
        $id = (string) $request->headers->get('webhook-id');
        $signed = false;

        foreach (self::$secrets[$source] ?? [] as $secret) {
            foreach (explode(' ', (string) $request->headers->get('webhook-signature')) as $signature) {
                $signed = $verifier->verifyFresh(
                    (string) base64_decode($secret, true),
                    $body,
                    substr($signature, 3),
                    (int) $request->headers->get('webhook-timestamp'),
                    300,
                    static fn (int $time, string $content): string => "{$id}.{$time}.{$content}",
                ) || $signed;
            }
        }

        return $signed;
    }
}
