<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

$kernel = 'src/Kernel';

return [
    'what is missing is not told' => [
        ["{$kernel}/Container/DefinitionErrorsPass.php", '$this->errors->add($runtimeException);', ''],
    ],
    'the replacement of a part does not reach who receives it' => [
        ["{$kernel}/Facade/AbstractFacade.php", 'self::registry($state[\'container\'], $accessor)->swap($accessor, $instance);', ''],
    ],
    'who already asked for a part keeps the one of before' => [
        'by' => ['i09'],
        ["{$kernel}/Facade/FacadeSwapPass.php", '->setShared(false)', '->setShared(true)'],
    ],
];
