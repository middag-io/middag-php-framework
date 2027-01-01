<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

return [
    'nothing is sent' => [
        'by' => ['n54'],
        ['src/Mail/Transport/RecipientReportingTransport.php', 'return $this->transport->send($message, $envelope);', 'return null;'],
    ],
    'every environment is a production' => [
        'by' => ['n54', 'n55'],
        ['src/Mail/Transport/ApplicationTransport.php', 'if (!$this->destination->isProduction) {', 'if (false) {'],
    ],
];
