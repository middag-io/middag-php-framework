<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

$data = 'src/Privacy/PersonalData.php';

return [
    'a place that failed in the export is not told' => [
        [$data, "                \$exported[\$place] = \$count;\n            } catch (PlaceFailedException) {\n                \$failed[] = \$place;", "                \$exported[\$place] = \$count;\n            } catch (PlaceFailedException) {"],
    ],
    'a place that failed in the erasure is not told' => [
        [$data, "                \$places[\$place] = \$this->eraseFrom(\$place, \$person);\n            } catch (PlaceFailedException) {\n                \$failed[] = \$place;", "                \$places[\$place] = \$this->eraseFrom(\$place, \$person);\n            } catch (PlaceFailedException) {"],
    ],
    'only the first place is called' => [
        [$data, 'return array_keys($this->places->getProvidedServices());', 'return array_slice(array_keys($this->places->getProvidedServices()), 0, 1);'],
    ],
];
