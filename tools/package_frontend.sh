#!/usr/bin/env bash
# Only generated browser runtime assets; no framework bootstrap or environment read.
set -euo pipefail

sha=$(git rev-parse HEAD)
[[ "$sha" =~ ^[0-9a-f]{40}$ && "${GITHUB_SHA:?}" == "$sha" ]]
[[ "${GITHUB_RUN_ID:?}" =~ ^[0-9]+$ && "${GITHUB_RUN_ATTEMPT:?}" =~ ^[0-9]+$ ]]
[[ $# == 1 && ! -e "$1" ]]
test -s public/build/manifest.json
test -s public/build/fonts-manifest.json
# Never follow links or ship source maps, hidden files or arbitrary extensions.
test ! -L public/build
test -z "$(find public/build ! -type d ! -type f -print -quit)"
test -z "$(find public/build -mindepth 1 -name '.*' -print -quit)"
test -z "$(find public/build -type f ! \( -name '*.json' -o -name '*.js' -o -name '*.css' -o -name '*.woff' -o -name '*.woff2' -o -name '*.ttf' -o -name '*.otf' -o -name '*.svg' -o -name '*.png' -o -name '*.jpg' -o -name '*.jpeg' -o -name '*.webp' -o -name '*.gif' -o -name '*.ico' -o -name '*.avif' \) -print -quit)"

mkdir -p "$1"
output=$(cd "$1" && pwd)
stage=$(mktemp -d)
trap 'rm -rf -- "$stage"' EXIT
mkdir -p "$stage/public"
cp -R public/build "$stage/public/build"
{
    printf 'sha=%s\nrun_id=%s\nrun_attempt=%s\n' "$sha" "$GITHUB_RUN_ID" "$GITHUB_RUN_ATTEMPT"
    printf 'node=%s\nnpm=%s\n' "$(node --version)" "$(npm --version)"
    sha256sum composer.lock package-lock.json
} > "$stage/BUILD_INFO.txt"
(
    cd "$stage"
    find public/build -type f -print0 | LC_ALL=C sort -z | xargs -0 sha256sum > SHA256SUMS
    sha256sum BUILD_INFO.txt >> SHA256SUMS
    tar -czf "$output/frontend.tar.gz" public/build BUILD_INFO.txt SHA256SUMS
)
(cd "$output" && sha256sum frontend.tar.gz > frontend.tar.gz.sha256)
