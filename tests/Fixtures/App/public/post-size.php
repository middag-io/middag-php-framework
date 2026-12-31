<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

echo json_encode(['fields' => count($_POST), 'files' => count($_FILES), 'body' => strlen((string) file_get_contents('php://input'))]);
