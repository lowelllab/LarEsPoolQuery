#!/bin/sh
set -eu

usage() {
    echo "Usage: sh scripts/check-release.sh '9.6.*' 12|13 DIST_DIRECTORY [--live | --prepare /empty/directory]" >&2
    exit 2
}
[ "$#" -ge 3 ] || usage
sdk=$1
laravel=$2
case "$sdk" in *[!0-9.*]*) usage ;; esac
printf '%s\n' "$sdk" | grep -Eq '^(7\.17|[89]\.[0-9]+)\.\*$' || usage
case "$laravel" in 12|13) ;; *) usage ;; esac
dist=$(cd "$3" && pwd -P)
root=$(cd "$(dirname "$0")/.." && pwd -P)
work=$(mktemp -d /tmp/esqb-install.XXXXXXXXXX)
trap 'rm -rf "$work"' EXIT
case "$#:${4:-}" in
    4:--live) dest=$work ;;
    5:--prepare)
        case "$5" in /*) ;; *) usage ;; esac
        [ -d "$5" ] && [ ! -L "$5" ] && [ -z "$(ls -A "$5")" ] || usage
        dest=$(cd "$5" && pwd -P)
        ;;
    *) usage ;;
esac
unset COMPOSER COMPOSER_VENDOR_DIR
# 仅对齐同一 SDK 和框架的版本。v1.0.0 不支持 Laravel 13。
cd "$dest"
if [ "$laravel" = 12 ]; then
    mkdir stable
    ES_TEST_EXPECTED_COMMIT=26d4e221d785438653ffd1120a19d8134fb17006 \
        sh "$root/scripts/check-laravel.sh" "$sdk" 12 v1.0.0 --prepare "$dest/stable"
    cp -R stable candidate
else
    mkdir candidate
fi
cd candidate
php "$root/tests/Laravel/artifact.php" prepare "$dist" "$sdk" "$laravel"
set -- update
if [ "$laravel" = 12 ]; then set -- update lowell/laravel-es-query-builder; fi
composer "$@" --no-dev --no-interaction --no-plugins --no-scripts --prefer-dist --no-progress --optimize-autoloader
php "$root/tests/Laravel/artifact.php" verify "$dist" "$sdk" "$laravel"
composer audit --locked --no-dev --no-interaction --no-plugins
if [ "$laravel" = 12 ]; then
    php "$root/scripts/check-api.php" ../stable/vendor/autoload.php vendor/autoload.php > ../api.json || {
        cat ../api.json >&2
        exit 1
    }
    cat ../api.json
    # 用原始清单和锁文件重新安装，避免复用上一版 vendor 掩盖回滚失败。
    mkdir ../rollback
    cd ../rollback
    cp ../stable/composer.json ../stable/composer.lock .
    composer install --no-dev --no-interaction --no-plugins --no-scripts --prefer-dist --no-progress --optimize-autoloader
    cmp composer.lock ../stable/composer.lock
    cmp composer.json ../stable/composer.json
    composer audit --locked --no-dev --no-interaction --no-plugins
fi
if [ "$dest" = "$work" ]; then
    sh "$root/scripts/probe-release.sh" "$laravel" "$dest"
fi
