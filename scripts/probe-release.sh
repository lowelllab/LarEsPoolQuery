#!/bin/sh
set -eu

# 在同一临时宿主切换已安装的依赖，保留 storage 下的结果缓存和所有权标记。
if [ "$#" -ne 2 ] || { [ "$1" != 12 ] && [ "$1" != 13 ]; }; then
    echo 'Usage: sh scripts/probe-release.sh 12|13 PREPARED_DIRECTORY' >&2
    exit 2
fi
hosts=$(cd "$2" && pwd -P)
export ES_TEST_LARAVEL="$1"
root=$(cd "$(dirname "$0")/.." && pwd -P)
cleanup() {
    if [ -f "$work/app/storage/lowell_esqb_test_upgrade_$run.owner" ]; then
        # 清理失败时保留所有权文件，避免丢失安全重试所需的信息。
        if ! php "$work/app/compatibility.php" cleanup "$run"; then
            echo "Probe cleanup failed for run $run. Preserved $work." >&2
            exit 1
        fi
    fi
    rm -rf "$work"
}
artisan() {
    env -i PATH="$PATH" APP_ENV=testing CACHE_STORE=file CACHE_DRIVER=file ES_CACHE_ENABLED=true \
        ES_CACHE_TTL=137 ES_WRITE_REFRESH=true ES_SKIP_BOOTSTRAP=false php artisan "$@" --no-interaction
}
activate() {
    cp -R "$dest/$1/vendor" "$work/next"
    if [ -d vendor ]; then
        artisan config:clear
        mv vendor "$work/before-$1"
    fi
    mv "$work/next" vendor
    cp "$dest/$1/composer.json" "$dest/$1/composer.lock" .
    artisan package:discover
}
publish() {
    artisan vendor:publish --tag=es-query-builder-config
    for file in elasticsearch.php es-fields.php; do
        cmp "config/$file" "vendor/lowell/laravel-es-query-builder/config/$file"
    done
}
probe() {
    artisan config:cache
    php compatibility.php "$1" "$run" "$baseline"
}
test_host() (
    dest=$1
    baseline=$2
    run=$(php -r 'echo bin2hex(random_bytes(8));')
    work=$(mktemp -d /tmp/esqb-live.XXXXXXXXXX)
    trap cleanup EXIT
    mkdir -p "$work/app/bootstrap/cache" "$work/app/config" "$work/app/storage/logs" "$work/app/storage/framework/cache/data" "$work/app/app"
    cd "$work/app"
    cp "$root/tests/Laravel/artisan" "$root/tests/Laravel/compatibility.php" "$root/tests/Laravel/releases.php" .
    cp "$root/tests/Laravel/bootstrap/app.php" bootstrap/
    if [ "$baseline" = fresh ]; then
        echo "<?php return ['serializable_classes' => false];" > config/cache.php
        activate candidate
        publish
        probe fresh
        exit 0
    fi

    activate stable
    publish
    # 模拟宿主自定义字段配置。升级只替换未改过的连接配置，保留字段文件和缓存。
    echo "<?php return ['host_catalog' => ['rank' => ['type' => 'integer']]];" > config/es-fields.php
    cp -R config "$work/original"
    probe stable
    activate candidate
    cmp config/elasticsearch.php "$work/original/elasticsearch.php"
    probe preview
    artisan config:clear
    mv config/elasticsearch.php "$work/previous.php"
    artisan vendor:publish --tag=es-query-builder-config
    cmp config/elasticsearch.php vendor/lowell/laravel-es-query-builder/config/elasticsearch.php
    cmp config/es-fields.php "$work/original/es-fields.php"
    probe candidate
    activate rollback
    cp "$work/original/"*.php config/
    cmp composer.lock "$dest/stable/composer.lock"
    cmp composer.json "$dest/stable/composer.json"
    probe rollback
)
matrix=$(php "$root/tests/Laravel/releases.php" "$1")
while read -r path version _; do
    test_host "$hosts/$path" "$version" </dev/null
done <<EOF
$matrix
EOF
if [ "$1" = 13 ]; then
    test_host "$hosts" fresh
fi
