#!/bin/sh
set -eu

# 全程使用临时 Git 仓库，不改动工作树或发布标签，支持 --network none。
verify=$(CDPATH= cd "$(dirname "$0")" && pwd)/verify-release-tag.sh
php "$(dirname "$verify")/test-packagist.php"
work=$(mktemp -d /tmp/esqb-tags.XXXXXXXXXX)
trap 'rm -rf "$work"' EXIT
repo=$work/repo
if command -v cygpath >/dev/null 2>&1; then repo=$(cygpath -m "$repo"); fi
lock=$work/composer.lock
unset GIT_DIR GIT_WORK_TREE GIT_COMMON_DIR GIT_INDEX_FILE ES_TEST_EXPECTED_COMMIT
git init -q "$repo"
cd "$repo"
git config user.name "Release test"
git config user.email "test@example.invalid"
git -c commit.gpgSign=false commit -qm stable --allow-empty
stable=$(git rev-parse HEAD)
git tag --no-sign v1.0.0
git -c commit.gpgSign=false commit -qm candidate --allow-empty
candidate=$(git rev-parse HEAD)
git tag --no-sign -a v2.0.0-RC1 -m candidate
git tag --no-sign nested/refs/tags/v2.0.0
git tag --no-sign v3.0.0 'HEAD^{tree}'
for tag in local v02.0.0 v2.0.0-rc3 v2.0.0-RC0 v2.0.0-RC01; do
    git tag --no-sign "$tag"
done

check() { sh "$verify" --offline "$repo" "$@"; }
reject() {
    if "$@" >"$work/out" 2>&1; then
        echo 'Expected verification to fail.' >&2
        exit 1
    fi
    if grep -q 'private-token' "$work/out"; then
        echo 'Verifier exposed repository credentials.' >&2
        exit 1
    fi
}
write_lock() {
    cat >"$lock" <<EOF
{"packages":[{"name":"lowell/laravel-es-query-builder","version":"$1","source":{"type":"git","url":"$2","reference":"$3"}${4:-}}]}
EOF
}
write_lock v1.0.0 "$repo" "$stable"
[ "$(check v1.0.0 "$lock")" = "$stable" ]
write_lock 2.0.0-RC1 "file://$repo" "$candidate"
[ "$(ES_TEST_EXPECTED_COMMIT="$candidate" check v2.0.0-RC1 "$lock")" = "$candidate" ]
reject env ES_TEST_EXPECTED_COMMIT="$stable" sh "$verify" --offline "$repo" v2.0.0-RC1
reject sh "$verify" --offline . v1.0.0
reject env GIT_CONFIG_COUNT=1 GIT_CONFIG_KEY_0=url.https://private-token@example.invalid/.insteadOf \
    GIT_CONFIG_VALUE_0="$repo" sh "$verify" --offline "$repo" v1.0.0
for tag in v2.0.0 v3.0.0 v2.0.0-RC2 local v02.0.0 v2.0.0-rc3 v2.0.0-RC0 v2.0.0-RC01 'v2.0.0-RC*' 'v2.0.0-RC1
v1.0.0'; do
    reject check "$tag"
done
write_lock v2.0.0 "$repo" "$candidate"
reject check v2.0.0-RC1 "$lock"
write_lock v2.0.0-RC1 "https://private-token@example.invalid" "$candidate"
reject check v2.0.0-RC1 "$lock"
write_lock v2.0.0-RC1 "$repo" "$stable"
reject check v2.0.0-RC1 "$lock"
write_lock v2.0.0-RC1 "$repo" "$candidate" ',"dist":{"reference":"wrong"}'
reject check v2.0.0-RC1 "$lock"
write_lock v2.0.0-RC1 "$repo" "$candidate" ',"dist":{"type":"path","url":"../package","reference":"'"$candidate"'"}'
reject check v2.0.0-RC1 "$lock"
echo '{"packages":[]}' >"$lock"
reject check v2.0.0-RC1 "$lock"
echo 'Release tag and Composer lock checks passed.'
