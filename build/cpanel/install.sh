#!/usr/bin/env bash
# Adds Prosper202 to cPanel's Jupiter theme, with the release it installs:
#   sudo build/cpanel/install.sh --zip=prosper202-<version>.zip --sha256=<digest from the release page>
# Run it again with a newer release to replace the one new installs get. It changes no account.
set -euo pipefail
# Accounts read what this puts down, whatever root's own umask is.
umask 022

stop() { echo "Error: $1" >&2; exit 1; }

here=$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)
cpanel=/usr/local/cpanel
kept=/usr/local/prosper202-cpanel
zip='' digest=''
for argument in "$@"; do
    case $argument in
        --zip=*) zip=${argument#--zip=} ;;
        --sha256=*) digest=${argument#--sha256=} ;;
        *) stop "'$argument' is not an option. Use --zip=FILE --sha256=HEX." ;;
    esac
done
[[ $digest =~ ^[0-9a-f]{64}$ ]] || stop "--sha256 is not 64 lowercase hexadecimal characters; copy it from the release page."
[[ -f $zip ]] || stop "--zip names no file."
[[ $EUID -eq 0 ]] || stop "Run this as root."
[[ -x $cpanel/scripts/install_plugin && -d $cpanel/base/frontend/jupiter ]] \
    || stop "This server has no cPanel with the Jupiter theme."

mkdir -p "$kept"
chmod 0755 "$kept"
# The copy only root can change is what is checked, and what the accounts read.
staged=$(mktemp "$kept/.release.XXXXXX")
trap 'rm -f "$staged"' EXIT
cp -- "$zip" "$staged"
[[ $(sha256sum "$staged" | cut -d' ' -f1) == "$digest" ]] || stop "The zip is not that release: its SHA-256 differs. Nothing was changed."
install -m 0644 "$here/../../bin/p202-bootstrap" "$kept/p202-bootstrap"
chmod 0644 "$staged"
# The digest is in the name, so an account never reads a zip and a digest of two releases.
mv -f "$staged" "$kept/release-$digest.zip"
printf '%s\n' "$digest" > "$kept/current.new"
chmod 0644 "$kept/current.new"
mv -f "$kept/current.new" "$kept/current"

page=$cpanel/base/frontend/jupiter/prosper202
mkdir -p "$page"
install -m 0644 "$here/plugin/index.live.php" "$here/plugin/PanelInstall.php" "$page/"
"$cpanel/scripts/install_plugin" "$here" --theme=jupiter

echo "Done. Accounts find Prosper202 under Software in cPanel."
echo "Choose who may use it in WHM: Packages, Feature Manager."
