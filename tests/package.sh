#!/bin/sh
set -eu
find upload -name vendor -prune -o -name '*.php' -print0 | xargs -0 -n1 php -l
php tests/endpoints.php
sh dev/build.sh
python3 -B tests/package.py
python3 tests/pdf.py
python3 dev/package.py --verify
sha256sum -c SHA256SUMS
php tests/languages.php
