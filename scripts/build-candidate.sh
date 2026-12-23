#!/bin/sh
set -eu

# 仅在临时仓库内打附注标签。真实仓库的标签和 composer.json 保持不变。
[ "$#" -eq 1 ] && [ -d "$1" ] && [ ! -L "$1" ] && [ -z "$(ls -A "$1")" ] || {
    echo 'Usage: sh scripts/build-candidate.sh EMPTY_DIRECTORY' >&2
    exit 2
}
out=$(cd "$1" && pwd -P)
root=$(cd "$(dirname "$0")/.." && pwd -P)
work=$(mktemp -d /tmp/esqb-dist.XXXXXXXXXX)
trap 'rm -rf "$work"' EXIT
unset GIT_DIR GIT_WORK_TREE GIT_INDEX_FILE GIT_COMMON_DIR
cd "$root"
version=$(php -r '
    require $argv[1];
    if (isset(RELEASE_COMMITS[CANDIDATE_VERSION])) exit(1);
    echo CANDIDATE_VERSION;
' "$root/tests/Laravel/releases.php")
name=lowell-laravel-es-query-builder-$version
git ls-files -- src config > "$work/files"
[ -s "$work/files" ] && [ -z "$(git ls-files --others --exclude-standard -- src config)" ] || {
    echo 'Expected tracked runtime files only. Review untracked files under src and config.' >&2
    exit 1
}
printf '%s\n' composer.json LICENSE README.md CHANGELOG.md UPGRADE.md \
    docs/releases/v1.0.0.md docs/releases/v2.0.0-RC1.md docs/releases/v2.0.0.md \
    docs/releases/v2.1.0.md docs/releases/v2.2.0.md >> "$work/files"
mkdir "$work/repo"
while IFS= read -r file; do
    [ -f "$file" ] && [ ! -L "$file" ] || exit 1
    mkdir -p "$work/repo/$(dirname "$file")"
    cp "$file" "$work/repo/$file"
done < "$work/files"
cd "$work/repo"
php -r '
    $m = json_decode(file_get_contents("composer.json"), false, flags: JSON_THROW_ON_ERROR);
    if ($m->name !== "lowell/laravel-es-query-builder" || isset($m->version)) exit(1);
    $m->version = $argv[1];
    $json = json_encode($m, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    if (file_put_contents("composer.json", $json.PHP_EOL) === false) exit(1);
' "$version"
# 统一提交时间、标识、行尾和权限，便于重复构建后逐字节比较。
export GIT_CONFIG_NOSYSTEM=1 GIT_CONFIG_GLOBAL=/dev/null TZ=UTC
export GIT_AUTHOR_NAME='Release rehearsal' GIT_AUTHOR_EMAIL='release@example.invalid'
export GIT_COMMITTER_NAME="$GIT_AUTHOR_NAME" GIT_COMMITTER_EMAIL="$GIT_AUTHOR_EMAIL"
export GIT_AUTHOR_DATE=2000-01-01T00:00:00Z GIT_COMMITTER_DATE=2000-01-01T00:00:00Z
git init -q
git -c core.autocrlf=input add --chmod=-x .
git commit -qm "Package v$version"
git tag -a "v$version" -m "Local package v$version"
revision=$(git rev-parse HEAD)
ES_TEST_EXPECTED_COMMIT="$revision" sh "$root/scripts/verify-release-tag.sh" --offline "$PWD" "v$version" >/dev/null
git archive --format=zip --prefix="$name/" -o "$out/$name.zip" "v$version"
cd "$out"
sha256sum "$name.zip" > "$name.zip.sha256"
echo "Local packaging commit $revision"
cat "$name.zip.sha256"
