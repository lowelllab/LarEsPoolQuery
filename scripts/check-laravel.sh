#!/bin/sh
set -eu

# 在全新的应用中安装依赖。发布标签从官方 GitHub 仓库解析，不能回退到工作树副本。
usage() {
    echo "Usage: sh scripts/check-laravel.sh '9.6.*' 13 [local|vX.Y.Z] [--live | --prepare /empty/directory]" >&2
    exit 2
}
[ "$#" -ge 2 ] || usage
sdk=$1
laravel=$2
shift 2
case "$sdk" in *[!0-9.*]*) usage ;; esac
printf '%s\n' "$sdk" | grep -Eq '^(7\.17|[89]\.[0-9]+)\.\*$' || usage
case "$laravel" in 11|12|13) ;; *) usage ;; esac
source=local
case "${1:-}" in ''|--*) ;; *) source=$1; shift ;; esac
case "$#:${1:-}" in
    0:|1:--live) ;;
    2:--prepare)
        case "$2" in /*) ;; *) usage ;; esac
        [ -d "$2" ] && [ ! -L "$2" ] && [ -z "$(ls -A "$2")" ] || usage
        ;;
    *) usage ;;
esac
root=$(cd "$(dirname "$0")/.." && pwd)
work=$(mktemp -d /tmp/esqb-laravel.XXXXXXXXXX)
trap 'rm -rf "$work"' EXIT
mkdir -p "$work/app/bootstrap"
cp "$root/tests/Laravel/artisan" "$root/tests/Laravel/check.php" "$work/app/"
cp "$root/tests/Laravel/bootstrap/app.php" "$work/app/bootstrap/"
cd "$work/app"
unset COMPOSER COMPOSER_VENDOR_DIR
if [ "$source" = local ]; then
    mkdir ../package
    cp -R "$root/composer.json" "$root/src" "$root/config" ../package/
    repository='{"type":"path","url":"../package","options":{"symlink":false,"versions":{"lowell/laravel-es-query-builder":"dev-local"}}}'
    version=dev-local
    reference=local
else
    case "$source" in *[!v0-9.]*) usage ;; esac
    printf '%s\n' "$source" | grep -Eq '^v[0-9]+\.[0-9]+\.[0-9]+$' || usage
    url=https://github.com/lowelllab/LarEsPoolQuery.git
    # 附注标签需要比对解引用后的提交，轻量标签直接指向提交。
    refs=$(git ls-remote --exit-code --tags "$url" "refs/tags/$source" "refs/tags/$source^{}")
    reference=$(printf '%s\n' "$refs" | awk '/\^\{\}$/ {peeled=$1} {sha=$1} END {print peeled ? peeled : sha}')
    printf '%s\n' "$reference" | grep -Eq '^[0-9a-f]{40}$' || exit 1
    if [ -n "${ES_TEST_EXPECTED_COMMIT:-}" ] && [ "$reference" != "$ES_TEST_EXPECTED_COMMIT" ]; then
        echo 'The published tag no longer points to the expected commit.' >&2
        exit 1
    fi
    # 直接通过 Git 读取公开标签，避免并行任务耗尽匿名 GitHub API 配额。
    repository='{"type":"git","url":"https://github.com/lowelllab/LarEsPoolQuery.git","only":["lowell/laravel-es-query-builder"]}'
    version=$source
fi
php_version=${ES_TEST_PHP_VERSION:-$(php -r 'echo PHP_VERSION;')}
case "$php_version" in *[!0-9.]*) usage ;; esac
cat >composer.json <<EOF
{
    "name": "lowell/es-query-builder-laravel-host",
    "type": "project",
    "repositories": [$repository],
    "require": {
        "laravel/framework": "^$laravel.0",
        "elasticsearch/elasticsearch": "$sdk",
        "lowell/laravel-es-query-builder": "$version"
    },
    "extra": {"expected-reference": "$reference"},
    "config": {"allow-plugins": false, "platform": {"php": "$php_version"}}
}
EOF
composer update --no-dev --no-interaction --no-plugins --no-scripts --prefer-dist --no-progress --optimize-autoloader
case "${1:-}" in
    --prepare)
        php check.php
        cp -R vendor composer.json composer.lock artisan check.php "$2/"
        mkdir "$2/bootstrap"
        cp bootstrap/app.php "$2/bootstrap/"
        ;;
    --live) php check.php --live ;;
    *) php check.php ;;
esac
