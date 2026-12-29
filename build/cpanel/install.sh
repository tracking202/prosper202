#!/usr/bin/env bash
# Adds Prosper202 to cPanel's Jupiter theme, with the release it installs:
#   sudo build/cpanel/install.sh --zip=prosper202-<version>.zip --sha256=<digest from the release page>
# Run it again with a newer release to replace the one new installs get.
#   sudo build/cpanel/install.sh --agent
# for a server whose p202-agent is paired for cPanel accounts: the agent installs, and WHM has a page too.
#   sudo build/cpanel/install.sh --remove
# takes either out. None of them changes an account, or a Prosper202 that is there.
set -euo pipefail
# Accounts read what this puts down, whatever root's own umask is.
umask 022

stop() { echo "Error: $1" >&2; exit 1; }

here=$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)
cpanel=/usr/local/cpanel
kept=/usr/local/prosper202-cpanel
agent=/usr/local/bin/p202-agent
admin=/var/cpanel/perl/Cpanel/Admin/Modules/Prosper202
whm=$cpanel/whostmgr/docroot/cgi/prosper202
page=$cpanel/base/frontend/jupiter/prosper202
mode=zip zip='' digest=''
for argument in "$@"; do
    case $argument in
        --zip=*) zip=${argument#--zip=} ;;
        --sha256=*) digest=${argument#--sha256=} ;;
        --agent) mode=agent ;;
        --remove) mode=remove ;;
        *) stop "'$argument' is not an option. Use --zip=FILE --sha256=HEX, or --agent, or --remove." ;;
    esac
done
[[ $mode = zip || $# -eq 1 ]] || stop "--$mode goes alone."
if [[ $mode = zip ]]; then
    [[ $digest =~ ^[0-9a-f]{64}$ ]] \
        || stop "--sha256 is not 64 lowercase hexadecimal characters; copy it from the release page."
    [[ -f $zip ]] || stop "--zip names no file."
fi
[[ $EUID -eq 0 ]] || stop "Run this as root."
[[ -x $cpanel/scripts/install_plugin && -d $cpanel/base/frontend/jupiter ]] \
    || stop "This server has no cPanel with the Jupiter theme."

# What --agent put down, but for the page, which each way writes over.
take_out_agent() {
    rm -f "$admin/Panel.pm" "$cpanel/Cpanel/API/Prosper202.pm" "$page/PanelAgent.php" "$whm/index.php" "$whm/PanelAgent.php"
    for directory in "$admin" "$whm"; do
        if [[ -d $directory ]]; then rmdir "$directory"; fi
    done
    # Last, as cPanel asks: this also restarts its service.
    if [[ -f /var/cpanel/apps/prosper202.conf ]]; then "$cpanel/bin/unregister_appconfig" /var/cpanel/apps/prosper202.conf; fi
}

if [[ $mode = remove ]]; then
    "$cpanel/scripts/uninstall_plugin" "$here" --theme=jupiter
    rm -f "$page/index.live.php" "$page/PanelInstall.php"
    take_out_agent
    if [[ -d $page ]]; then rmdir "$page"; fi
    rm -f "$kept"/release-*.zip "$kept/current" "$kept/p202-bootstrap"
    if [[ -d $kept ]]; then rmdir "$kept"; fi
    echo "Done. cPanel and WHM no longer show Prosper202; every install goes on."
    exit
fi

if [[ $mode = agent ]]; then
    [[ $("$agent" status 2>&1) == *'May make cPanel accounts here'* ]] \
        || stop "p202-agent is not paired for cPanel accounts on this server: see agent/PROTOCOL.md."
    mkdir -p "$admin" "$whm" "$page" /var/cpanel/apps
    chmod 0755 "$admin" "$whm" "$page" /var/cpanel/apps
    install -m 0644 "$here/perl/Panel.pm" "$admin/"
    install -m 0644 "$here/perl/Prosper202.pm" "$cpanel/Cpanel/API/"
    install -m 0644 "$here/plugin/PanelInstall.php" "$here/plugin/PanelAgent.php" "$page/"
    install -m 0644 "$here/plugin/agent.live.php" "$page/index.live.php"
    install -m 0755 "$here/whm/index.php" "$whm/"
    install -m 0644 "$here/plugin/PanelAgent.php" "$whm/"
    "$cpanel/scripts/install_plugin" "$here" --theme=jupiter
    "$cpanel/bin/register_appconfig" "$here/whm/prosper202.conf"
    echo "Done. WHM has Prosper202 under Plugins; accounts find it under Software in cPanel."
    echo "An account can install it once the partner account opens it for this server (POST /v1/hosts/{id}/panel)."
    echo "Choose who may use it in WHM: Packages, Feature Manager."
    exit
fi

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

take_out_agent
mkdir -p "$page"
install -m 0644 "$here/plugin/index.live.php" "$here/plugin/PanelInstall.php" "$page/"
"$cpanel/scripts/install_plugin" "$here" --theme=jupiter

echo "Done. Accounts find Prosper202 under Software in cPanel."
echo "Choose who may use it in WHM: Packages, Feature Manager."
