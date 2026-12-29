<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

$library = 'src';

return [
    'the id of a stranger is kept' => [
        ["{$library}/Http/EventListener/RequestIdListener.php", 'if ($this->trustedCallers === [] || !RequestId::isValid($sent)) {', 'return $sent; if (false) {'],
    ],
    'the job has another id' => [
        ["{$library}/Bus/Worker/RequestIdListener.php", '$event->setEnvelope($event->getEnvelope()->with(new RequestIdStamp($id)));', ''],
    ],
    'a refusal is reported' => [
        ["{$library}/Observability/ErrorReports.php", '$event->getResponse()->getStatusCode() >= 500', 'true'],
    ],
    'who receives and is down stops the request' => [
        ["{$library}/Observability/ErrorReports.php", "        } catch (Throwable \$throwable) {\n            \$this->failed(\$throwable);\n        }\n    }", "        } catch (Throwable \$throwable) {\n            throw \$throwable;\n        }\n    }"],
    ],
    'the id of a stranger is the one of the request' => [
        'by' => ['o03', 'o04'],
        ["{$library}/Http/EventListener/RequestIdListener.php", '$this->requestId->set(RequestId::generate(),', '$this->requestId->set(RequestId::isValid($request->headers->get(RequestId::HEADER)) ? $request->headers->get(RequestId::HEADER) : RequestId::generate(),'],
    ],
    'nothing is said at the start' => [
        'by' => ['o17'],
        ["{$library}/Runtime/StandaloneApp.php", 'if ($moduleLoader->compiled() && $reports instanceof ErrorReports) {', 'if (false) {'],
    ],
    'an error is reported when it happens, and again at the end' => [
        'by' => ['o13'],
        ["{$library}/Observability/ErrorReports.php", '        $this->trace = $this->trace();', '        $this->trace = $this->trace();' . "\n" . '        $this->report($this->ofRequest, self::SERVER_ERROR, $this->trace);'],
    ],
];
