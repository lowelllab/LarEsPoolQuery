#!/bin/sh
set -eu

# 在临时宿主安装当前工作树的运行时文件，不复制宿主的 vendor、锁文件或环境配置。
# --prepare 可让联网的 Composer 与只连测试集群的 PHP 分开运行。
usage() {
    echo "Usage: sh scripts/check-consumer.sh '8.19.*' 12 [--live | --prepare /empty/directory]" >&2
    exit 2
}

case "$#:${3:-}" in
    2:|3:--live) ;;
    4:--prepare)
        case "$4" in /*) ;; *) usage ;; esac
        [ -d "$4" ] && [ ! -L "$4" ] && [ -z "$(ls -A "$4")" ] || usage
        ;;
    *) usage ;;
esac
echo "$1" | grep -Eq '^(7\.17|[89]\.[0-9]+)\.\*$' || usage
case "$2" in 11|12|13) ;; *) usage ;; esac

root=$(cd "$(dirname "$0")/.." && pwd)
work=$(mktemp -d /tmp/esqb-consumer.XXXXXXXXXX)
trap 'rm -rf "$work"' EXIT
mkdir "$work/package" "$work/app"
cp -R "$root/composer.json" "$root/src" "$root/config" "$work/package/"
cp "$root/tests/Consumer/composer.json" "$root/tests/Consumer/check.php" "$work/app/"
cd "$work/app"
unset COMPOSER COMPOSER_VENDOR_DIR
# 旧版三节点探针使用 PHP 8.2。独立验证 Illuminate 13 时按当前 CLI 解析依赖。
if [ "$2" = 13 ]; then
    composer config --unset platform.php
fi
composer update --no-dev --no-plugins --no-scripts --no-interaction --no-progress --prefer-dist --optimize-autoloader \
    --with "elasticsearch/elasticsearch:$1" --with "illuminate/cache:^$2" \
    --with "illuminate/pagination:^$2" --with "illuminate/support:^$2"
case "${3:-}" in
    --prepare)
        php check.php
        cp -R vendor composer.json composer.lock check.php "$4/"
        ;;
    --live) php check.php --live ;;
    *) php check.php ;;
esac
