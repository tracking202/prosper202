#!/usr/bin/env bash
# Packages the plugins: build.sh free|pro [--licence-approved] [--out DIR]
#
# The repository's owner has not yet released this code under the GPL. Without --licence-approved the zip
# says so in its header, and is for testing only. With it, the zip carries the GPL header and text that
# WordPress.org requires: use it only once the owner has agreed (LICENSING.md).
set -euo pipefail
HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
which=${1:-}; shift || true
approved=no; out="$HERE/../dist"
while [ $# -gt 0 ]; do
  case $1 in
    --licence-approved) approved=yes; shift;;
    --out) out=$2; shift 2;;
    *) echo "build.sh: unknown option $1" >&2; exit 2;;
  esac
done
case $which in
  free) slug=prosper202-order-attribution;;
  pro) slug=prosper202-order-attribution-pro;;
  *) echo "usage: build.sh free|pro [--licence-approved] [--out DIR]" >&2; exit 2;;
esac
[ -d "$HERE/$slug" ] || { echo "build.sh: $slug does not exist" >&2; exit 1; }

work=$(mktemp -d); trap 'rm -rf "$work"' EXIT
mkdir -p "$out"; out="$(cd "$out" && pwd)"
cp -R "$HERE/$slug" "$work/$slug"
find "$work/$slug" \( -name '.*' -o -name '*.map' -o -name '*.orig' \) -mindepth 1 -prune -exec rm -rf {} +

if [ "$approved" = yes ]; then
  licence='GPLv2 or later'; uri='https://www.gnu.org/licenses/gpl-2.0.html'
  cp "$HERE/gpl-2.0.txt" "$work/$slug/license.txt"
else
  licence='Not released yet: for testing only (GPLv2 or later is planned)'; uri='https://github.com/tracking202/prosper202/blob/master/LICENSE'
fi
for file in "$work/$slug/$slug.php" "$work/$slug/readme.txt"; do
  [ -f "$file" ] || continue
  sed -i.bak -e "s|@@LICENSE@@|$licence|" -e "s|@@LICENSE_URI@@|$uri|" "$file"; rm -f "$file.bak"
done
if grep -rl '@@LICENSE' "$work/$slug" >&2; then echo "build.sh: a licence mark was left unfilled" >&2; exit 1; fi

# One wrong version in one file is an update that never arrives.
version=$(sed -n 's/^ \* Version: *//p' "$work/$slug/$slug.php")
constant=$(sed -n "s/^define('PROSPER202_[A-Z_]*VERSION', '\(.*\)');/\1/p" "$work/$slug/$slug.php")
[ "$version" = "$constant" ] || { echo "build.sh: header says $version, constant says $constant" >&2; exit 1; }
if [ -f "$work/$slug/readme.txt" ]; then
  stable=$(sed -n 's/^Stable tag: *//p' "$work/$slug/readme.txt")
  [ "$version" = "$stable" ] || { echo "build.sh: header says $version, readme.txt says $stable" >&2; exit 1; }
fi

find "$work" -exec touch -t 202701010000 {} +
zip="$out/$slug.zip"; rm -f "$zip"
(cd "$work" && find "$slug" -type f | LC_ALL=C sort | zip -q -X -@ "$zip")
bytes=$(wc -c < "$zip")
[ "$bytes" -lt 10000000 ] || { echo "build.sh: $bytes bytes; WordPress.org takes less than 10 MB" >&2; exit 1; }
echo "$zip $version $bytes bytes, licence: $licence"
