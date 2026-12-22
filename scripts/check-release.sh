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
install_candidate() (
    cd candidate
    php "$root/tests/Laravel/artifact.php" prepare "$dist" "$sdk" "$laravel"
    composer update "$@" --no-dev --no-interaction --no-plugins --no-scripts --prefer-dist --no-progress --optimize-autoloader
    php "$root/tests/Laravel/artifact.php" verify "$dist" "$sdk" "$laravel"
    composer audit --locked --no-dev --no-interaction --no-plugins
)

# 每个基线有独立的锁和已安装的宿主，更新时只允许替换本包。
upgrade() (
    cd "$1"
    reference=$(php -r 'require $argv[1]; echo RELEASE_COMMITS[$argv[2]];' "$root/tests/Laravel/releases.php" "$2")
    mkdir stable
    ES_TEST_EXPECTED_COMMIT="$reference" \
        sh "$root/scripts/check-laravel.sh" "$sdk" 12 "v$2" --prepare "$PWD/stable"
    cp -R stable candidate
    install_candidate lowell/laravel-es-query-builder
    php "$root/scripts/check-api.php" stable/vendor/autoload.php candidate/vendor/autoload.php > api.json || {
        cat api.json >&2
        exit 1
    }
    cat api.json
    # 用原始清单和锁文件重新安装，避免复用上一版 vendor 掩盖回滚失败。
    mkdir rollback
    cd rollback
    cp ../stable/composer.json ../stable/composer.lock .
    composer install --no-dev --no-interaction --no-plugins --no-scripts --prefer-dist --no-progress --optimize-autoloader
    cmp composer.lock ../stable/composer.lock
    cmp composer.json ../stable/composer.json
    composer audit --locked --no-dev --no-interaction --no-plugins
)

if [ "$laravel" = 12 ]; then
    # 保留原始的 v1 目录结构和 api.json，v2 用子目录避免覆盖。
    upgrade "$dest" 1.0.0
    mkdir "$dest/from-v2"
    upgrade "$dest/from-v2" 2.0.0
else
    cd "$dest"
    mkdir candidate
    install_candidate
fi
if [ "$dest" = "$work" ]; then
    sh "$root/scripts/probe-release.sh" "$laravel" "$dest"
fi
