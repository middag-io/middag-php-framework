<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Translation;

/**
 * The existence check the Symfony translator contract does not offer (FW-023).
 *
 * `has()` is true when the host catalogue holds an entry for the id, as
 * `MessageCatalogue::has()` is. An entry whose target equals its source counts.
 * A host whose lookup echoes the id for a missing string (Moodle returns
 * `[[key]]`) must treat that echo as missing. A translator that cannot tell
 * returns false. The validation error serializer asks the probe first and uses
 * the message's default text when the answer is false.
 *
 * @api
 */
interface TranslationProbeInterface
{
    public function has(string $id, ?string $domain = null, ?string $locale = null): bool;
}
