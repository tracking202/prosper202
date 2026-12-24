#!/usr/bin/env bash
#
# Asks every Tracking202 address the shipped code names whether it answers, so
# a release never points installs at one that does not. The Release workflow
# runs it on a tag, before the build. OurAddressesTest holds this list to the
# addresses in the tree.
#
# Usage: scripts/check-service-addresses.sh
# Exits 0 when each answers as said below, 1 when one does not.

set -uo pipefail

# address, then what the page has to hold: the right service, not a parked name.
ADDRESSES=(
    'https://my.prosper202.com/api/v2/premium-p202/version|"version"'
    'https://my.prosper202.com/api/customers/login|</form>'
    'https://mcp.prosper202.com/|Prosper202 for AI assistants'
    'https://prosper202.com/|<title>Prosper202'
    'https://ads.prosper202.com/prosper202-home/|<html'
)
# These send people on; where they end has to be on the site.
REDIRECTS=(
    'https://support.prosper202.com/|https://prosper202.com/'
)

body=$(mktemp)
trap 'rm -f "$body"' EXIT
bad=0

ask() { # ask <curl option or empty> <address>: "<status> <address it ended at>"
    curl -sS ${1:+"$1"} --proto '=https' --max-time 20 --retry 2 --retry-all-errors \
        -o "$body" -w '%{http_code} %{url_effective}' "$2" 2>&1
}

for entry in "${ADDRESSES[@]}"; do
    address=${entry%%|*} holds=${entry#*|}
    : > "$body"
    # No redirect is followed: an address that only sends on is not the service.
    said=$(ask '' "$address")
    if [[ $said == "200 "* ]] && grep -qF -- "$holds" "$body"; then
        echo "ok    $address"
    else
        echo "::error::$address did not answer as it should: $said"
        bad=1
    fi
done
for entry in "${REDIRECTS[@]}"; do
    address=${entry%%|*} ends=${entry#*|}
    said=$(ask -L "$address")
    if [[ $said == "200 $ends"* ]]; then
        echo "ok    $address"
    else
        echo "::error::$address did not lead to $ends: $said"
        bad=1
    fi
done
if [ "$bad" != 0 ]; then
    echo "Installs of this version would call these addresses. Fix them, then tag again (RELEASING.md)." >&2
fi
exit "$bad"
