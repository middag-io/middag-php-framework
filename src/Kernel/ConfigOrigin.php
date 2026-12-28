<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Kernel;

use InvalidArgumentException;
use Middag\Framework\Kernel\Enum\ConfigSource;

/**
 * The source that answered for a setting, and never its value: the answer may
 * go to a screen or to a log also when the setting is a secret.
 *
 * @api
 */
final readonly class ConfigOrigin
{
    /**
     * @param ConfigSource       $source     the source whose value was used
     * @param null|string        $name       the name of the variable or of the option in that source; null for the default
     * @param list<ConfigSource> $overridden the sources that also had a value, and lost
     */
    public function __construct(
        public ConfigSource $source,
        public ?string $name = null,
        public array $overridden = [],
    ) {
        if (in_array($source, $overridden, true)) {
            throw new InvalidArgumentException('The source that answered for a setting is not also overridden.');
        }
    }
}
