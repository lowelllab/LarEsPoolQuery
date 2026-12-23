#!/bin/sh
set -eu

cd "$(dirname "$0")/.."
if [ ! -f vendor/autoload.php ] || [ ! -d vendor/elastic/transport ]; then
    echo 'First install the development dependencies with elasticsearch/elasticsearch 9.6.*.' >&2
    exit 2
fi

# 只扫描旧 SDK 源码以补全符号，运行时仍使用宿主的单一 SDK。
# 离线环境可传入工具和旧版 vendor 的绝对路径。
if [ -z "${PHPSTAN_BIN:-}" ] && [ -z "${ES7_VENDOR:-}" ]; then
    tools=$(mktemp -d /tmp/esqb-phpstan.XXXXXXXXXX)
    trap 'rm -rf "$tools"' EXIT
    unset COMPOSER COMPOSER_VENDOR_DIR
    composer require --working-dir="$tools" --no-plugins --no-scripts --no-interaction \
        --no-progress --prefer-dist phpstan/phpstan:2.4.0 'elasticsearch/elasticsearch:7.17.*'
    export ES7_VENDOR="$tools/vendor"
    PHPSTAN_BIN="$ES7_VENDOR/phpstan/phpstan/phpstan.phar"
fi
: "${ES7_VENDOR:?Set both ES7_VENDOR and PHPSTAN_BIN, or neither}"
: "${PHPSTAN_BIN:?Set both ES7_VENDOR and PHPSTAN_BIN, or neither}"
php "$PHPSTAN_BIN" analyse -c scripts/phpstan/phpstan.neon --no-progress --memory-limit=1G
# 按模块递归分析，新增字段、DSL、分页和观测代码自动进入较高级别检查。
php "$PHPSTAN_BIN" analyse -c scripts/phpstan/phpstan.neon --no-progress --memory-limit=1G \
    --level=5 src/Cache src/Document src/Support src/Query src/Pagination src/Observability
