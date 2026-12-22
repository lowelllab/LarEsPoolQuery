#!/bin/sh
set -eu

# 仅输出标签指向的提交。传入宿主 lock 时同时核对包的版本、Git 来源及提交。
usage() {
    echo 'Usage: [ES_TEST_EXPECTED_COMMIT=SHA] sh scripts/verify-release-tag.sh [--offline /absolute/git/repo] vX.Y.Z[-RCN] [composer.lock]' >&2
    exit 2
}
fail() { echo "$1" >&2; exit 1; }

url=https://github.com/lowelllab/LarEsPoolQuery.git
protocol=https
if [ "${1:-}" = --offline ]; then
    [ "$#" -ge 3 ] || usage
    case "$2" in
        /*) ;;
        [a-zA-Z]:/*) command -v cygpath >/dev/null 2>&1 || usage ;;
        *) usage ;;
    esac
    url=$(CDPATH= cd "$2" 2>/dev/null && pwd -P) || usage
    if command -v cygpath >/dev/null 2>&1; then url=$(cygpath -m "$url"); fi
    protocol=file
    shift 2
fi
[ "$#" -eq 1 ] || [ "$#" -eq 2 ] || usage
tag=$1
case "$tag" in *[!v0-9.RC-]*) usage ;; esac
printf '%s\n' "$tag" | grep -Eq '^v(0|[1-9][0-9]*)\.(0|[1-9][0-9]*)\.(0|[1-9][0-9]*)(-RC[1-9][0-9]*)?$' || usage

# 不允许 Git 的 insteadOf 配置重定向到其他仓库，也不把含凭据的诊断输出到 CI。
export GIT_TERMINAL_PROMPT=0 GIT_ALLOW_PROTOCOL="$protocol"
unset GIT_DIR GIT_COMMON_DIR GIT_WORK_TREE
resolved=$(git ls-remote --get-url "$url" 2>/dev/null) || fail 'Failed to resolve repository URL.'
[ "$resolved" = "$url" ] || fail 'Unexpected Git repository URL rewrite.'
ref=refs/tags/$tag
refs=$(git -c http.followRedirects=false ls-remote --exit-code --tags "$url" "$ref" "$ref^{}" 2>/dev/null) ||
    fail 'Release tag not found or repository unavailable.'
# ls-remote 支持后缀匹配，必须精确核对完整 ref。附注标签取解引用后的提交。
sha=$(printf '%s\n' "$refs" | awk -v ref="$ref" '
    $2 == ref {base=$1; n++}
    $2 == ref "^{}" {peeled=$1; p++}
    END {if (n != 1 || p > 1) exit 1; print (p ? peeled : base)}
') || fail 'Missing or ambiguous release tag.'
printf '%s\n' "$sha" | grep -Eq '^[0-9a-f]{40}$' || fail 'Invalid Git reference.'
if [ "$protocol" = file ]; then
    [ "$(git -C "$url" cat-file -t "$sha" 2>/dev/null)" = commit ] || fail 'Tag must point to a commit.'
fi
if [ -n "${ES_TEST_EXPECTED_COMMIT:-}" ] && [ "$sha" != "$ES_TEST_EXPECTED_COMMIT" ]; then
    fail 'Release tag does not point to the expected commit.'
fi

if [ "$#" -eq 2 ]; then
    [ -f "$2" ] || fail 'Missing composer.lock.'
    php -r '
        [, $file, $url, $tag, $sha, $protocol] = $argv;
        $lock = json_decode((string) @file_get_contents($file), true);
        $packages = $lock["packages"] ?? null;
        if (!is_array($packages) || !array_is_list($packages)) exit(1);
        $matches = array_values(array_filter($packages, static fn ($p) =>
            ($p["name"] ?? null) === "lowell/laravel-es-query-builder"));
        if (count($matches) !== 1) exit(1);
        $p = $matches[0];
        $urls = $protocol === "file" ? [$url, "file://".$url] : [$url];
        if (!in_array($p["version"] ?? null, [$tag, substr($tag, 1)], true)
            || ($p["source"]["type"] ?? null) !== "git"
            || !in_array($p["source"]["url"] ?? null, $urls, true)
            || ($p["source"]["reference"] ?? null) !== $sha) exit(1);
        // --prefer-dist 可能优先选用归档，不能只检查 source。
        if (isset($p["dist"]) && ($protocol !== "https"
            || ($p["dist"]["type"] ?? null) !== "zip"
            || ($p["dist"]["reference"] ?? null) !== $sha
            || ($p["dist"]["url"] ?? null) !== "https://api.github.com/repos/lowelllab/LarEsPoolQuery/zipball/$sha")) exit(1);
    ' -- "$2" "$url" "$tag" "$sha" "$protocol" || fail 'Locked package does not match the release tag and repository.'
fi
printf '%s\n' "$sha"
