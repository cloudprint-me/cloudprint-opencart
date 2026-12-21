#!/bin/sh
set -eu
cd "$(dirname "$0")/.."
export COMPOSER_CACHE_DIR="$PWD/.local/composer"
(
    cd upload/system/library/cloudprint
    composer validate --no-check-publish
    composer install --prefer-dist --no-dev --no-interaction --no-progress
    composer check-platform-reqs --no-dev
    composer audit --no-dev --locked
)
sh dev/fonts.sh
python3 dev/package.py
