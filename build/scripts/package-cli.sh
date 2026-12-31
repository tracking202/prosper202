#!/usr/bin/env bash
#
# Package each cross-built p202 on its own, with checksums, for people who
# want the CLI without the server zip.
#
# Usage: build/scripts/package-cli.sh <go-cli/dist> <version> <LICENSE> <output dir>
# Output: p202_<version>_<os>_<arch>.tar.gz (.zip for Windows), each holding
#         the binary and LICENSE, and checksums.txt over all of them.
set -euo pipefail

if [ "$#" -ne 4 ]; then
    echo "Usage: $0 <go-cli/dist> <version> <LICENSE> <output dir>" >&2
    exit 2
fi
BUILT="$1" VERSION="$2" LICENSE_FILE="$3" OUT="$4"

# The version is a file name and a URL: only what version.php allows.
if ! printf '%s' "$VERSION" | grep -qxE '[0-9]+\.[0-9]+\.[0-9]+(-[A-Za-z0-9]+)?'; then
    echo "Error: '$VERSION' is not a version" >&2
    exit 1
fi
if command -v sha256sum >/dev/null 2>&1; then
    sha256() { sha256sum "$@"; }
elif command -v shasum >/dev/null 2>&1; then
    sha256() { shasum -a 256 "$@"; }
else
    echo "Error: neither sha256sum nor shasum is installed" >&2
    exit 1
fi

PLATFORMS="linux-amd64 linux-arm64 darwin-amd64 darwin-arm64 windows-amd64 windows-arm64"

# Every binary is there before anything is written: five archives of six
# would publish as if they were all of them.
for platform in $PLATFORMS; do
    binary="$BUILT/$platform/p202"
    case "$platform" in windows-*) binary="$binary.exe" ;; esac
    if [ ! -s "$binary" ]; then
        echo "Error: $binary is missing or empty; run make -C go-cli all" >&2
        exit 1
    fi
done
if [ ! -s "$LICENSE_FILE" ]; then
    echo "Error: $LICENSE_FILE is missing or empty" >&2
    exit 1
fi

mkdir -p "$OUT"
OUT="$(cd "$OUT" && pwd)"
WORK="$(mktemp -d)"
trap 'rm -rf "${WORK:?}"' EXIT
mkdir "$WORK/out"

archives=()
for platform in $PLATFORMS; do
    os="${platform%-*}" arch="${platform#*-}"
    name="p202_${VERSION}_${os}_${arch}"
    stage="$WORK/$platform"
    mkdir "$stage"
    cp "$LICENSE_FILE" "$stage/LICENSE"
    chmod 0644 "$stage/LICENSE"
    binary=p202
    if [ "$os" = windows ]; then
        binary=p202.exe
    fi
    cp "$BUILT/$platform/$binary" "$stage/$binary"
    chmod 0755 "$stage/$binary"
    if [ "$os" = windows ]; then
        archive="$name.zip"
        (cd "$stage" && zip -qX "$WORK/out/$archive" "$binary" LICENSE)
    else
        archive="$name.tar.gz"
        tar -czf "$WORK/out/$archive" -C "$stage" "$binary" LICENSE
    fi
    archives+=("$archive")
done

(cd "$WORK/out" && sha256 "${archives[@]}" > checksums.txt)
mv -f "$WORK"/out/* "$OUT/"

echo "CLI archives ready in $OUT:"
cat "$OUT/checksums.txt"
