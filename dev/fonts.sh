#!/bin/sh
set -eu
cd upload/system/library/cloudprint
mkdir -p fonts
cd fonts

fetch() {
    name="$1" digest="$2" url="$3"
    if [ ! -s "$name" ]; then
        curl -fsSL --retry 3 "$url" -o "$name.download"
        if [ "${4:-}" = base64 ]; then
            base64 -d "$name.download" > "$name.part"
            rm "$name.download"
        else
            mv "$name.download" "$name.part"
        fi
        echo "$digest  $name.part" | sha256sum -c -
        mv "$name.part" "$name"
    fi
    echo "$digest  $name" | sha256sum -c -
}

android=https://android.googlesource.com/platform/frameworks/base/+/android-4.4_r1/data/fonts
nanum=https://raw.githubusercontent.com/google/fonts/1c96438dec81b2b5078557d91315e31fb29b9462/ofl/nanumgothic
fetch DroidSansFallback.ttf 97320619b0f1ce4a7cda74cf064a0ce44ef3091287bc42755597e177cccf94c2 \
    "$android/DroidSansFallbackFull.ttf?format=TEXT" base64
fetch DroidSansFallback-NOTICE.txt 38751245389e1e23f73e6f5384b5cbe7fa972cc4410c5adc9c04b082a0b9561a \
    "$android/NOTICE?format=TEXT" base64
fetch NanumGothic-Regular.ttf 76f45ef4a6bcff344c837c95a7dcc26e017e38b5846d5ae0cdcb5b86be2e2d31 \
    "$nanum/NanumGothic-Regular.ttf"
fetch NanumGothic-OFL.txt eeacf16032901d0ed0456876ec77b8f0fda6b3fecec7d972f8543eb602e6c30f \
    "$nanum/OFL.txt"
fetch DejaVu-LICENSE.txt 7a083b136e64d064794c3419751e5c7dd10d2f64c108fe5ba161eae5e5958a93 \
    https://raw.githubusercontent.com/dejavu-fonts/dejavu-fonts/version_2_37/LICENSE

php <<'PHP'
<?php
declare(strict_types=1);

require '../vendor/autoload.php';

$families = [];
foreach (['droid sans fallback' => 'DroidSansFallback', 'nanum gothic' => 'NanumGothic-Regular'] as $name => $prefix) {
    $font = FontLib\Font::load($prefix . '.ttf');
    $font->parse();
    $font->saveAdobeFontMetrics($prefix . '.ufm');
    $font->close();
    $families[$name] = array_fill_keys(['normal', 'bold', 'italic', 'bold_italic'], $prefix);
}
file_put_contents('installed-fonts.json', json_encode($families, JSON_THROW_ON_ERROR));
PHP
