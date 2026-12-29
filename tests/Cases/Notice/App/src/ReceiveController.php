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

use Middag\Framework\Exception\MiddagAuthenticationException;
use Middag\Framework\Http\Attribute\Auth;
use Middag\Framework\Http\Attribute\Csrf;
use Middag\Framework\Http\Request\RequestPayload;
use Middag\Framework\Security\Enum\SignatureEncoding;
use Middag\Framework\Security\HmacSignatureVerifier;
use Psr\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/** As an application writes it: the limit of calls came before, by the framework. */
final class ReceiveController
{
    /** @var array<string, list<string>> the secrets of each sender, by its name */
    public static array $secrets = [];

    public static ?string $effect = null;

    /** The receiver writes what is signed, and one may forget the time. */
    public static bool $forgetsTheTime = false;

    public function __construct(private readonly ClockInterface $clock) {}

    #[Route('/notices/{source}', name: 'notices', methods: ['POST'])]
    #[Auth(login: false)]
    #[Csrf(disabled: true)]
    public function receive(string $source, Request $request): Response
    {
        $body = $request->getContent();

        if (!$this->isSigned($source, $request, $body)) {
            throw new MiddagAuthenticationException('The signature does not hold.');
        }

        // What is not JSON is answered by the library, as in any route.
        $notice = RequestPayload::extract($request);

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
                    static fn (int $time, string $content): string => self::$forgetsTheTime ? "{$id}.{$content}" : "{$id}.{$time}.{$content}",
                ) || $signed;
            }
        }

        return $signed;
    }
}
