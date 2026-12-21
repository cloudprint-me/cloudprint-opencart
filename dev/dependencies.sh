#!/bin/sh
set -eu
apk add --no-cache composer curl openssl python3 unzip poppler-utils \
    php84-calendar php84-ctype php84-dom php84-fileinfo php84-gd php84-intl php84-mysqli php84-pdo_sqlite \
    php84-pecl-pcov php84-session php84-simplexml php84-tokenizer php84-xml php84-xmlwriter
printf '%s\n' 'pcov.enabled=0' 'memory_limit=384M' > /etc/php84/conf.d/99-cloudprint.ini
