<?php
declare(strict_types=1);

use CloudPrint\Languages;
use CloudPrint\Pdf;

$module = getcwd() . '/upload/system/library/cloudprint/';
require $module . 'failure.php';
require $module . 'languages.php';
require $module . 'pdf.php';

define('DIR_CACHE', getcwd() . '/cache/');
define('DIR_IMAGE', getcwd() . '/image/');
define('HTTPS_CATALOG', 'https://store.example/');
mkdir(DIR_CACHE);
mkdir(DIR_IMAGE . 'catalog', 0700, true);

$pdf = new Pdf();
foreach (Languages::NAMES as $locale => $name) {
    $label = (new Languages($locale, '', 'en-gb'))->testLabel($locale);
    $bytes = $pdf->sample($locale, $label);
    if ($bytes !== $pdf->sample($locale, $label)) {
        throw new RuntimeException("Unstable PDF for $name");
    }
    file_put_contents("$locale.pdf", $bytes);
}

// Only the first two images belong to the catalog and have valid local sources.
imagepng(imagecreatetruecolor(11, 8), DIR_IMAGE . 'catalog/logo.png');
imagejpeg(imagecreatetruecolor(12, 8), DIR_IMAGE . 'catalog/photo.jpg');
imagepng(imagecreatetruecolor(13, 8), DIR_IMAGE . 'catalog/blocked.png');
copy(DIR_IMAGE . 'catalog/blocked.png', DIR_IMAGE . 'private.png');
symlink(DIR_IMAGE . 'private.png', DIR_IMAGE . 'catalog/linked.png');
$html = <<<'HTML'
<body>
    <p>Order SKU-2401 · Київ · Łódź</p>
    <table><tr><th>التوصيل</th><td>رقم الطلب 12345</td></tr></table>
    <img src="/image/catalog/logo.png">
    <img src="https://store.example/image/catalog/photo.jpg">
    <img src="https://outside.invalid/image/catalog/blocked.png">
    <img src="//outside.invalid/image/catalog/blocked.png">
    <img src="file:///image/catalog/blocked.png">
    <img src="/image/catalog/../private.png">
    <img src="/image/catalog/linked.png">
    <script>hidden-script</script>
    <svg><text>hidden-vector</text></svg>
    <iframe src="https://outside.invalid/">hidden-frame</iframe>
    <style>@import url(https://outside.invalid/print.css);</style>
</body>
HTML;
file_put_contents('order.pdf', $pdf->render($html, 'ar-sa'));
