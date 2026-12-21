<?php
declare(strict_types=1);

use CloudPrint\Languages;

require __DIR__ . '/../upload/system/library/cloudprint/languages.php';

$english = new Languages('en', '', '');
foreach (Languages::NAMES as $code => $name) {
    $language = new Languages($code, '', 'en-gb');
    if ($language->current !== $code || array_diff_key($english->labels, $language->labels)
        || array_diff_key($language->labels, $english->labels) || $language->testLabel($code) === '') {
        throw new RuntimeException("Invalid language catalog for $name");
    }
}
