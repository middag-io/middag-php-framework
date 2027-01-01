<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Kernel\Enum;

/**
 * Where the value of a setting came from. The four cases are the whole list.
 *
 * @api
 */
enum ConfigSource: string
{
    /** A variable of the environment, or a value the host forces in its configuration file. */
    case Environment = 'environment';

    /** A value that a person saved on a screen of the host. */
    case Screen = 'screen';

    /** A value that the application gave when it started. */
    case File = 'file';

    /** No source had a value: the default of the caller. */
    case Default = 'default';
}
