#!/bin/sh
set -eu

# 在全新的应用中安装依赖。发布标签从官方 GitHub 仓库解析，不能回退到工作树副本。
usage() {
    echo "Usage: sh scripts/check-laravel.sh '9.6.*' 13 [local|vX.Y.Z|vX.Y.Z-RCN|packagist:vX.Y.Z] [--live | --prepare /empty/directory]" >&2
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
public=false
case "$source" in
    packagist:v*-*) usage ;;
    packagist:v*) public=true; source=${source#packagist:} ;;
esac
if [ "$source" = local ]; then
    [ -z "${ES_TEST_EXPECTED_COMMIT:-}" ] || usage
    mkdir ../package
    cp -R "$root/composer.json" "$root/src" "$root/config" ../package/
    repository='{"type":"path","url":"../package","options":{"symlink":false,"versions":{"lowell/laravel-es-query-builder":"dev-local"}}}'
    version=dev-local
    reference=local
else
    reference=$(sh "$root/scripts/verify-release-tag.sh" "$source")
    if [ "$public" = true ]; then
        # 仅在公共源同步到目标提交后安装。ES_PACKAGIST_WAIT_SECONDS 默认 0，只查一次。
        unset COMPOSER_REPO_PACKAGIST COMPOSER_REPOSITORIES
        export COMPOSER_HOME="$work/home" COMPOSER_CACHE_DIR="$work/cache" GIT_ALLOW_PROTOCOL=none
        php "$root/tests/Laravel/packagist.php" metadata "$source" "$reference"
        repository=''
    else
        # 直接通过 Git 读取公开标签，避免并行任务耗尽匿名 GitHub API 配额。
        repository='{"type":"git","url":"https://github.com/lowelllab/LarEsPoolQuery.git","only":["lowell/laravel-es-query-builder"]}'
    fi
    version=$source
fi
if [ -n "$repository" ]; then repository="\"repositories\": [$repository],"; fi
php_version=${ES_TEST_PHP_VERSION:-$(php -r 'echo PHP_VERSION;')}
case "$php_version" in *[!0-9.]*) usage ;; esac
cat >composer.json <<EOF
{
    "name": "lowell/es-query-builder-laravel-host",
    "type": "project",
    $repository
    "require": {
        "laravel/framework": "^$laravel.0",
        "elasticsearch/elasticsearch": "$sdk",
        "lowell/laravel-es-query-builder": "$version"
    },
    "extra": {"expected-reference": "$reference"},
    "config": {"allow-plugins": false, "platform": {"php": "$php_version"}}
}
EOF
if ! composer update --no-dev --no-interaction --no-plugins --no-scripts --prefer-dist --no-progress --optimize-autoloader; then
    if [ "$public" = true ]; then
        echo "Packagist install failed for $source. No GitHub VCS fallback." >&2
    fi
    exit 1
fi
if [ "$source" != local ]; then
    ES_TEST_EXPECTED_COMMIT="$reference" sh "$root/scripts/verify-release-tag.sh" "$source" composer.lock >/dev/null
fi
if [ "$public" = true ]; then
    php "$root/tests/Laravel/packagist.php" installed "$source" "$reference"
fi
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
