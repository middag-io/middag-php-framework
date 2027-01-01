<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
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
    'after a place that failed the others are not erased' => [
        'by' => ['p11'],
        [$data, "                \$places[\$place] = \$this->eraseFrom(\$place, \$person);\n            } catch (PlaceFailedException) {\n                \$failed[] = \$place;", "                \$places[\$place] = \$this->eraseFrom(\$place, \$person);\n            } catch (PlaceFailedException) {\n                \$failed[] = \$place;\n                break;"],
    ],
    'the reason of what stays is lost' => [
        'by' => ['p05'],
        ['src/Privacy/PlaceErasure.php', "        if (\$count === 0) {\n            return \$this;\n        }\n\n        \$kept", "        if (true) {\n            return \$this;\n        }\n\n        \$kept"],
    ],
    'what ends by itself is lost' => [
        'by' => ['p05'],
        ['src/Privacy/PlaceErasure.php', '$expiring[$days] = ($expiring[$days] ?? 0) + $count;', ''],
    ],
    'what was detached is lost' => [
        'by' => ['p05'],
        ['src/Privacy/PlaceErasure.php', 'return new self($erased, $anonymized, detached: $detached);', 'return new self($erased, $anonymized);'],
    ],
    'what the other places gave does not count when one failed' => [
        'by' => ['p03'],
        [$data, "                \$exported[\$place] = \$count;\n            } catch (PlaceFailedException) {\n                \$failed[] = \$place;", "                \$exported[\$place] = \$count;\n            } catch (PlaceFailedException) {\n                \$failed[] = \$place;\n                break;"],
    ],
];
