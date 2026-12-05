<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Form\Validation;

use Middag\Framework\Exception\MiddagException;

/**
 * Raised inside {@see EcmaScriptPattern} when it meets a construct it refuses;
 * the message names that construct. It never leaves the translator: the public
 * entry points turn it into a null result or a reason string.
 *
 * @internal
 */
final class PatternRefusal extends MiddagException {}
