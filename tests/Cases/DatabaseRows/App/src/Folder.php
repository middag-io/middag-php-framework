<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Cases\DatabaseRows\App\src;

use Middag\Framework\Database\Attribute\Column;
use Middag\Framework\Database\Attribute\Key;
use Middag\Framework\Database\Attribute\Table;

#[Table('folder')]
#[Column('id', 'varchar', length: 20, notnull: true)]
#[Key('primary', ['id'], name: 'primary')]
final class Folder {}
