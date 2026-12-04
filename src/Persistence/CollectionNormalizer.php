<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Persistence;

use Symfony\Component\Serializer\Normalizer\NormalizerAwareInterface;
use Symfony\Component\Serializer\Normalizer\NormalizerAwareTrait;
use Symfony\Component\Serializer\Normalizer\NormalizerInterface;

/**
 * Serializes a {@see Collection} the way `json_encode()` does: the output of
 * its `jsonSerialize()` (models through their own `jsonSerialize()`, so
 * `$hidden` and `$visible` hold, loaded relations included), normalized
 * further by the serializer it is registered in.
 *
 * The single serializer factory registers it (the framework's own
 * `JsonSerializableNormalizer` would not tell a collection from any other
 * JsonSerializable and would stop at the first level). It is registered by the
 * integrator, not here.
 *
 * @api
 */
final class CollectionNormalizer implements NormalizerAwareInterface, NormalizerInterface
{
    use NormalizerAwareTrait;

    /**
     * @param array<string, mixed> $context
     *
     * @return array<array-key, mixed>
     */
    public function normalize(mixed $data, ?string $format = null, array $context = []): array
    {
        if (!$data instanceof Collection) {
            return [];
        }

        $items = $data->jsonSerialize();

        if (!isset($this->normalizer)) {
            return $items;
        }

        return array_map(
            fn (mixed $item): mixed => is_scalar($item) || $item === null ? $item : $this->normalizer->normalize($item, $format, $context),
            $items,
        );
    }

    /**
     * @param array<string, mixed> $context
     */
    public function supportsNormalization(mixed $data, ?string $format = null, array $context = []): bool
    {
        return $data instanceof Collection;
    }

    /**
     * @return array<class-string|string, null|bool>
     */
    public function getSupportedTypes(?string $format): array
    {
        return [Collection::class => true];
    }
}
