#!/bin/bash
# Is a change to the click path safe to ship?
#
#   bash tests/live/hot-path.sh              this checkout, uncommitted work included, against where it left its version branch
#   bash tests/live/hot-path.sh replay       the same requests to both: every answer, cookie and stored row, by name
#   bash tests/live/hot-path.sh kill         PHP killed in the middle of its writes: no click or conversion in part
#   bash tests/live/hot-path.sh latency      the time each redirect and pixel adds, against its budget
#   bash tests/live/hot-path.sh prove        planted defects, each of which the above must find
#
# With no name it runs replay, kill and latency. tests/live/README.md ("The
# hot path") says what each shows and what it cannot. It needs PHP, a C
# compiler, Linux, vendor/ and a MySQL it may create databases on; no
# instance, and no network but loopback.
#
# --base REF|DIR       what to compare with
# --candidate REF|DIR  what to judge (this checkout)
# --requests N         replayed requests (10000)
# --seed N             another stream of them (202)
# --samples N          timed rounds (500)
# --random N           kills at a random moment, per kind of request (6)
#
# P202_DB_HOST / P202_DB_PORT / P202_DB_USER / P202_DB_PASS  (127.0.0.1 / 3306 / root / empty)
# P202_DB            prefix of the scratch databases, DROPPED and recreated (p202_hotpath_test)
# P202_PHP_FPM       the php-fpm that serves the latency run (the one on PATH, else php -S)
# P202_HOTPATH_WORK  where the copies, the logs and differences.ndjson are kept (a temporary directory, removed after a clean run)
#
# Exits 0 when all is well, 1 when something differs, is in part or is over
# its budget, 2 when a part could not run or could not tell.

set -uo pipefail

HERE=$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)
REPO=$(cd "$HERE/../.." && pwd)
# shellcheck source=tests/live/guard.sh
. "$HERE/guard.sh"

usage() { sed -n '2,/^$/s/^# \{0,1\}//p' "${BASH_SOURCE[0]}"; exit 2; }

PARTS=(); BASE=''; CANDIDATE=$REPO; REQUESTS=10000; SEED=202; SAMPLES=500; RANDOM_KILLS=6
while [ $# -gt 0 ]; do
    case $1 in
        replay|kill|latency|prove) PARTS+=("$1"); shift; continue ;;
        --base|--candidate|--requests|--seed|--samples|--random) [ $# -ge 2 ] || usage ;;
        *) usage ;;
    esac
    case $1 in
        --base) BASE=$2 ;;
        --candidate) CANDIDATE=$2 ;;
        --requests) REQUESTS=$2 ;;
        --seed) SEED=$2 ;;
        --samples) SAMPLES=$2 ;;
        --random) RANDOM_KILLS=$2 ;;
    esac
    shift 2
done
[ ${#PARTS[@]} -gt 0 ] || PARTS=(replay kill latency)
for number in "$REQUESTS" "$SEED" "$SAMPLES" "$RANDOM_KILLS"; do
    [[ $number =~ ^[0-9]+$ ]] || { echo "not a number: $number" >&2; exit 2; }
done

export P202_DB=${P202_DB:-p202_hotpath_test}
p202_require_scratch_db "$P202_DB" || exit 2

if [ -z "$BASE" ]; then
    version=$(sed -n "s/.*\$version_string *= *'\([0-9.]*\)'.*/\1/p" "$REPO/202-config/version.php")
    for branch in "origin/$version" origin/master; do
        BASE=$(git -C "$REPO" merge-base HEAD "$branch" 2>/dev/null) && break
    done
    if [ -z "$BASE" ]; then
        echo "No origin/$version or origin/master here to compare with: git fetch, or name one with --base" >&2
        exit 2
    fi
    # An earlier version merged in here was replayed by its own pull requests:
    # where the version branch has not got it yet, what is new here is new to that.
    while read -r earlier; do
        [ "$(printf '%s\n' "$earlier" "$version" | sort -V | head -1)" = "$earlier" ] && [ "$earlier" != "$version" ] || continue
        merged=$(git -C "$REPO" merge-base HEAD "origin/$earlier") || continue
        git -C "$REPO" merge-base --is-ancestor "$merged" "$BASE" || BASE=$merged
    done < <(git -C "$REPO" for-each-ref --format='%(refname:lstrip=3)' refs/remotes/origin | grep -xE '[0-9]+(\.[0-9]+)+' | sort -V)
fi

WORK=${P202_HOTPATH_WORK:-$(mktemp -d)}
mkdir -p "$WORK" && WORK=$(cd "$WORK" && pwd) || exit 2
common=(--repo="$REPO" --work="$WORK")
echo "base $BASE, candidate $CANDIDATE, databases ${P202_DB}_*, kept in $WORK"

worst=0
part() { # $1 = its name, the rest = the command
    printf '\n\033[1m== %s\033[0m\n' "$1"
    shift
    "$@"
    local code=$?
    # A difference outranks "could not tell", and anything else is a crash.
    case $code in
        0) ;;
        1) worst=1 ;;
        *) [ $worst -eq 1 ] || worst=2 ;;
    esac
}
for name in "${PARTS[@]}"; do
    case $name in
        replay) part "Replay" php "$HERE/hot-path/replay.php" "${common[@]}" --base="$BASE" --candidate="$CANDIDATE" --requests="$REQUESTS" --seed="$SEED" ;;
        kill) part "Kill" php "$HERE/hot-path/kill.php" "${common[@]}" --candidate="$CANDIDATE" --random="$RANDOM_KILLS" ;;
        latency) part "Latency" php "$HERE/hot-path/latency.php" "${common[@]}" --base="$BASE" --candidate="$CANDIDATE" --samples="$SAMPLES" ;;
        prove)
            part "Proof of the replay" php "$HERE/hot-path/replay.php" "${common[@]}" --base="$BASE" --prove --seed="$SEED"
            part "Proof of the kill test" php "$HERE/hot-path/kill.php" "${common[@]}" --candidate="$BASE" --prove
            part "Proof of the verdict" php "$HERE/hot-path/latency.php" --prove
            ;;
    esac
done

if [ $worst -eq 0 ] && [ -z "${P202_HOTPATH_WORK:-}" ]; then
    rm -rf "$WORK"
fi
exit $worst
