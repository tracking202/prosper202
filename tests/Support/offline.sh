#!/bin/bash
# Tests\Support\OfflineRun for the shell passes: what a script that sources
# this starts reaches no host by name (tests/live/README.md, "Off the network").
# Sourced, not executed; guard.sh sources it for the passes that source guard.sh.
#
# P202_TESTS_ONLINE=yes-i-mean-it leaves the network open.

if [ "${P202_TESTS_ONLINE:-}" = "yes-i-mean-it" ]; then
    echo "P202_TESTS_ONLINE is set: this run can reach live services" >&2
else
    export RES_OPTIONS="${RES_OPTIONS:+$RES_OPTIONS }attempts:0"
    export SYSTEMD_NSS_RESOLVE_NETWORK=0 SYSTEMD_NSS_RESOLVE_CACHE=0
    [ "${PHP_INI_SCAN_DIR-unset}" = "" ] || PHP_INI_SCAN_DIR="${PHP_INI_SCAN_DIR:-}:"
    PHP_INI_SCAN_DIR="$PHP_INI_SCAN_DIR$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)/offline"
    export PHP_INI_SCAN_DIR
    unset http_proxy HTTP_PROXY https_proxy HTTPS_PROXY all_proxy ALL_PROXY no_proxy NO_PROXY
fi
