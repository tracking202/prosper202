#!/usr/bin/env bash
# Prosper202 verification ladder.
#
# Runs each tier the environment can support and prints a scope report that
# distinguishes PASS, FAIL and SKIP. A tier that could not run is never
# reported as passing, because conflating "did not run" with "passed" is the
# failure this script exists to prevent (CLAUDE.md error pattern #10).
#
# Exit codes:
#   0  every tier that ran passed
#   1  at least one tier failed
#   2  bad usage
#
# Skips never affect the exit code. Read the report, not just the code.

set -uo pipefail

ALL_TIERS="syntax phpstan phpcs unit go golangci schema patterns actionlint swift kotlin openapi"

usage() {
    cat <<'EOF'
Usage: verify.sh [options]

  (no options)     run every tier the environment supports
  --probe          detect the environment and report tier availability only
  --changed        run only the tiers implied by the working-tree diff
  --since REF      compare against REF instead of the working tree, so a
                   change that is already committed still selects tiers
  --plan           print the tiers --changed would run, without running them
                   (with --changed and --since in any order)
  --tier NAME      run one tier (repeatable)
  --list           list tier names
  -h, --help       this message

Tiers: syntax phpstan phpcs unit go golangci schema patterns actionlint swift kotlin

Tiers 8 (live end-to-end) and 9 (agent eval) are deliberately not scripted.
They need a running instance and a decision about what to exercise. See
SKILL.md.
EOF
}

# ---------------------------------------------------------------- setup

SELF=$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)
if ROOT=$(git rev-parse --show-toplevel 2>/dev/null); then
    :
else
    ROOT=$(cd "$SELF/../../../.." && pwd)
fi
cd "$ROOT" || { echo "cannot cd to repo root" >&2; exit 2; }

# Mode flags are read whole, so their order does not matter.
PROBE=0
CHANGED=0
PLAN=0
# Empty means "compare against the working tree"; --since sets a ref.
DIFF_BASE=""
SELECTED=""

while [ $# -gt 0 ]; do
    case "$1" in
        --probe)   PROBE=1 ;;
        --changed) CHANGED=1 ;;
        --since)
            shift
            [ $# -gt 0 ] || { echo "--since needs a ref" >&2; exit 2; }
            DIFF_BASE=$1
            git rev-parse --verify --quiet "$DIFF_BASE^{commit}" >/dev/null \
                || { echo "--since: no such commit: $DIFF_BASE" >&2; exit 2; }
            ;;
        --plan)    PLAN=1 ;;
        --list)    echo "$ALL_TIERS" | tr ' ' '\n'; exit 0 ;;
        --tier)
            shift
            [ $# -gt 0 ] || { echo "--tier needs a name" >&2; exit 2; }
            SELECTED="$SELECTED $1"
            ;;
        -h|--help) usage; exit 0 ;;
        *) echo "unknown option: $1" >&2; usage >&2; exit 2 ;;
    esac
    shift
done

# --plan lists what --changed selects; --probe and --tier choose otherwise.
if [ "$PROBE" = 1 ] && { [ "$CHANGED" = 1 ] || [ "$PLAN" = 1 ] || [ -n "$SELECTED" ]; }; then
    echo "--probe reports the environment only; it does not combine with --changed, --plan or --tier" >&2; exit 2
fi
if [ -n "$SELECTED" ] && { [ "$CHANGED" = 1 ] || [ "$PLAN" = 1 ]; }; then
    echo "--tier names the tiers to run; it does not combine with --changed or --plan, which select them from the diff" >&2; exit 2
fi
MODE=run
[ "$PROBE" = 1 ] && MODE=probe
[ "$CHANGED" = 1 ] && MODE=changed
[ "$PLAN" = 1 ] && MODE=plan

# A linked vendor/ resolves every class to the checkout it points at, so the
# ladder would report on that tree, not this one. The ladder's own tests
# borrow the repo's tools that way and say so.
if [ -L vendor ] && [ "${P202_VERIFY_ALLOW_LINKED_VENDOR:-}" != 1 ]; then
    echo "vendor/ is a symbolic link to $(readlink vendor): its autoloader loads that checkout's classes, not this one's. Copy it (cp -a) or run composer install here." >&2
    exit 2
fi

# ---------------------------------------------------- environment probe

have() { command -v "$1" >/dev/null 2>&1; }

PHPUNIT_CMD=""
PHPSTAN_CMD=""
VENDOR_STATE="absent"

# What makes a vendor/ "full" is that composer finished, not that a directory
# exists. `[ -d vendor/bin ]` was the first test here, and one hand-written
# file satisfies it: an agent working around the partial vendor had put a
# phpstan shim in vendor/bin, which flipped this to "full" and so switched OFF
# both partial-vendor branches below — the unit tier then blamed 76
# missing-class errors on the interpreter version, and the phpstan tier
# stopped separating the Symfony class.notFound errors from real findings.
# Neither report was true, and both looked like ordinary output.
#
# Composer's own manifest is the authority, and a manifest can still describe
# packages whose directories never landed (the sandbox this was found in had
# no installed.json at all, and empty vendor/phpunit/phpunit and
# vendor/symfony/console), so check both. Deciding on a directory anyone may
# write into is what made the first version wrong.
if [ -f vendor/autoload.php ]; then
    if [ ! -f vendor/composer/installed.json ]; then
        VENDOR_STATE="partial"
    elif find vendor -mindepth 2 -maxdepth 2 -type d -empty -print -quit 2>/dev/null | grep -q .; then
        VENDOR_STATE="partial"
    else
        VENDOR_STATE="full"
    fi
fi

if [ -x vendor/bin/phpunit ]; then
    PHPUNIT_CMD="vendor/bin/phpunit"
elif [ -f phpunit-10.phar ] && have php; then
    PHPUNIT_CMD="php phpunit-10.phar --bootstrap vendor/autoload.php"
fi

if [ -x vendor/bin/phpstan ]; then
    PHPSTAN_CMD="vendor/bin/phpstan"
elif [ -f phpstan.phar ] && have php; then
    PHPSTAN_CMD="php phpstan.phar"
fi

# A `go` on PATH is not necessarily a `go` that answers. Wrappers (ax, and
# some version-manager shims) exit 0 while emitting nothing, and golangci-lint
# reads GOROOT and GOCACHE out of `go env`, so it dies on "unexpected end of
# JSON input" before it lints a line. Walk the candidates and take the first
# that actually replies; the tiers then use that binary and put its directory
# first on PATH so the tools they shell out to resolve the same one.
GO_BIN=""
find_working_go() {
    local dir candidate search
    search="$PATH:/opt/homebrew/bin:/usr/local/go/bin:/usr/local/bin:/usr/bin"
    local IFS=:
    for dir in $search; do
        [ -n "$dir" ] || continue
        candidate="$dir/go"
        [ -x "$candidate" ] || continue
        if [ -n "$("$candidate" env GOROOT 2>/dev/null)" ]; then
            GO_BIN="$candidate"
            return 0
        fi
    done
    return 1
}
if [ -d go-cli ]; then
    find_working_go || true
fi

PHPCS_CMD=""
if [ -x vendor/bin/phpcs ]; then
    PHPCS_CMD="vendor/bin/phpcs"
elif have phpcs; then
    PHPCS_CMD="phpcs"
fi

# The PHP files a change touches: tracked modifications plus untracked new
# files. Every consumer of "which PHP changed" goes through here, because the
# first version of this script kept two copies of that selection and one of
# them forgot untracked files, which a reviewer caught after the same bug had
# been fixed in scripts/check-code-patterns.sh.
changed_php_files() {
    {
        if [ -n "$DIFF_BASE" ]; then
            # REF against the working tree, so committed and uncommitted
            # changes are both selected.
            git diff --name-only "$DIFF_BASE" -- '*.php' 2>/dev/null
        else
            git diff --name-only HEAD -- '*.php' 2>/dev/null
            git diff --name-only --cached -- '*.php' 2>/dev/null
        fi
        git ls-files --others --exclude-standard -- '*.php' 2>/dev/null
    } | awk 'NF' | sort -u
}

# The subset that still exists. A deletion-only change lists paths that are
# gone; a tier that "examines" those examines nothing, and two tiers were
# caught reporting PASS for exactly that.
existing_changed_php_files() {
    local f
    changed_php_files | while IFS= read -r f; do
        [ -f "$f" ] && printf '%s\n' "$f"
    done
}

SCHEMA_DB_READY=no
if [ -n "${P202_TEST_DB_HOST:-}" ] && [ -n "${P202_TEST_DB_NAME:-}" ]; then
    SCHEMA_DB_READY=yes
fi

reason_for() {
    case "$1" in
        syntax)
            have php || { echo "php not on PATH"; return; }
            php_is_real || { echo "the \`php\` on PATH does not answer as an interpreter (a stub or wrapper?), so no PHP tier can run"; return; }
            ;;
        phpstan)
            [ -n "$PHPSTAN_CMD" ] || { echo "no vendor/bin/phpstan and no phpstan.phar (see references/sandbox-recovery.md)"; return; }
            [ -f phpstan.neon.dist ] || { echo "phpstan.neon.dist missing"; return; }
            ;;
        phpcs)
            [ -n "$PHPCS_CMD" ] || { echo "no vendor/bin/phpcs and no phpcs on PATH"; return; }
            ;;
        unit)
            [ -n "$PHPUNIT_CMD" ] || { echo "no vendor/bin/phpunit and no phpunit-10.phar (see references/sandbox-recovery.md)"; return; }
            [ -f phpunit.ci.xml ] || { echo "phpunit.ci.xml missing; this tier mirrors CI's invocation"; return; }
            [ -f vendor/autoload.php ] || { echo "vendor/autoload.php missing; run composer dump-autoload --dev"; return; }
            ;;
        go|golangci)
            [ -d go-cli ] || { echo "go-cli/ missing"; return; }
            if [ -z "$GO_BIN" ]; then
                if have go; then
                    echo "no working go found; the one on PATH ($(command -v go)) answers \`go env\` with nothing, and no fallback replied either"
                else
                    echo "go not on PATH"
                fi
                return
            fi
            if [ "$1" = golangci ]; then
                have golangci-lint || { echo "golangci-lint not installed"; return; }
            fi
            ;;
        schema)
            [ -n "$PHPUNIT_CMD" ] || { echo "phpunit unavailable"; return; }
            [ -f vendor/autoload.php ] || { echo "vendor/autoload.php missing; run composer dump-autoload --dev"; return; }
            [ -f phpunit.ci.xml ] || { echo "phpunit.ci.xml missing; this tier mirrors CI's invocation"; return; }
            [ "$SCHEMA_DB_READY" = yes ] || { echo "set P202_TEST_DB_HOST and P202_TEST_DB_NAME to a SCRATCH database (this tier drops and recreates tables)"; return; }
            ;;
        patterns)
            [ -x scripts/check-code-patterns.sh ] || { echo "scripts/check-code-patterns.sh not executable"; return; }
            git rev-parse --git-dir >/dev/null 2>&1 || { echo "not a git working tree"; return; }
            ;;
        actionlint)
            have actionlint || { echo "actionlint not installed (brew install actionlint, or the download script CI uses)"; return; }
            [ -d .github/workflows ] || { echo ".github/workflows/ missing"; return; }
            ;;
        swift)
            [ -d sdk/ios-attribution ] || { echo "sdk/ios-attribution/ not in this tree"; return; }
            have swift || { echo "swift not installed (on Linux the swift.org toolchain tarball for your distro runs with no extra packages; see references/sandbox-recovery.md)"; return; }
            ;;
        kotlin)
            [ -d sdk/android-attribution ] || { echo "sdk/android-attribution/ not in this tree"; return; }
            have java || { echo "no JDK (java) on PATH; the SDK's core needs only a JDK 17+"; return; }
            have "${P202_GRADLE:-gradle}" || { echo "gradle not on PATH (set P202_GRADLE, or install Gradle 8.14 from services.gradle.org)"; return; }
            ;;
        openapi)
            [ -f docs/openapi.yaml ] || { echo "docs/openapi.yaml not in this tree"; return; }
            [ -x scripts/check-openapi-yaml.py ] || { echo "scripts/check-openapi-yaml.py missing or not executable"; return; }
            have python3 || { echo "python3 not on PATH"; return; }
            python3 -c 'import yaml' >/dev/null 2>&1 || { echo "python3 has no yaml module (pip install pyyaml==6.0.2, the version CI's OpenAPI job installs)"; return; }
            ;;
    esac
    echo ""
}

# ------------------------------------------------------------ tier runs

# Exit status 77 from a run_* function means "could not run", not "failed".
# The dispatcher turns it into a SKIP with a reason. Some breakage is only
# visible once the tool starts: a golangci-lint built against a different Go
# toolchain loads packages and then dies on missing export data, which is an
# environment gap and not a finding about this code.
readonly TIER_COULD_NOT_RUN=77
COULD_NOT_RUN_REASON=""
# A tier that fails may attach context for the reader. It is context only:
# a FAIL with a note is still a FAIL and still sets the exit code.
FAIL_NOTE=""
# A tier that passes may attach a caveat the same way: a PASS with a note is
# still a PASS, but the reader is told what this environment could not
# have seen. Used when the local toolchain is newer than CI's.
PASS_NOTE=""

run_syntax() {
    local status=0
    find . -path ./vendor -prune -o -path ./.git -prune -o \
        -type f -name '*.php' -print0 | xargs -0 -r -n1 php -l >/dev/null || status=1
    find . -path ./vendor -prune -o -path ./.git -prune -o \
        -type f -name '*.sh' -print0 | xargs -0 -r -n1 bash -n || status=1
    return $status
}

# On a partial vendor PHPStan reports a known set of errors that are the
# environment, not the code: `cli/` classes that extend Symfony Console
# classes composer never delivered ("extends unknown class Symfony\\..."),
# six of them at the time of writing. A tier that is FAIL on every run in
# that environment carries no information, so those are separated out. The
# shape is specific (identifier class.notFound, path under cli/, Symfony in
# the message), and anything else stays a FAIL with the counts on the line.
#
# One more condition, added after a reviewer pointed out that a change which
# misspells a Symfony superclass prints the same text: an error counts as
# environmental only when its file is one the change did not touch. Symfony
# classes come from vendor, so nothing in an unchanged file can have been
# broken by the change; the same text in a changed or new file is the
# change's to answer for.
#
# PHPStan also prints each of those errors a second time, as a top-level
# "Error message "…" cannot be ignored, use excludePaths instead." (the
# config's ignore entries name them, and class.notFound cannot be ignored).
# Counted as findings, those echoes put "5 other" on every partial-vendor run,
# which teaches the reader to skip the number. An echo is environmental when
# the error it quotes was; an echo of anything else is still a finding.
phpstan_partial_vendor_split() { # $1 = json output; $2 = changed php files, newline separated; prints "ENV OTHER"
    CHANGED="$2" php -r '
        $j = json_decode(stream_get_contents(STDIN), true);
        $changed = array_filter(array_map("trim", explode("\n", (string) getenv("CHANGED"))));
        $isChanged = function (string $path) use ($changed): bool {
            foreach ($changed as $c) {
                if ($path === $c || str_ends_with($path, "/" . $c)) { return true; }
            }
            return false;
        };
        $env = 0; $other = 0; $envMessages = [];
        foreach (($j["files"] ?? []) as $path => $f) {
            $messages = $f["messages"] ?? [];
            $symfonyParentMissing = false;
            foreach ($messages as $m) {
                $isEnv = !$isChanged((string) $path)
                    && preg_match("#(^|/)cli/#", (string) $path)
                    && preg_match("/unknown class Symfony\\\\|Symfony\\\\[A-Za-z\\\\]+ not found/", (string) ($m["message"] ?? ""));
                if ($isEnv) { $env++; $envMessages[] = (string) $m["message"]; $symfonyParentMissing = true; }
            }
            foreach ($messages as $m) {
                if (in_array((string) ($m["message"] ?? ""), $envMessages, true)) { continue; }
                // #[\Override] on a method of a class whose Symfony parent never
                // arrived overrides nothing PHPStan can see: the same missing
                // class, in the same unchanged file.
                $isEnv = $symfonyParentMissing && ($m["identifier"] ?? "") === "method.override";
                if ($isEnv) { $env++; } else { $other++; }
            }
        }
        foreach (($j["errors"] ?? []) as $e) {
            $echo = preg_match("/^Error message \"(.*)\" cannot be ignored, use excludePaths instead\\.$/s", (string) $e, $q) === 1;
            if ($echo && in_array($q[1], $envMessages, true)) { $env++; } else { $other++; }
        }
        echo $env, " ", $other;
    ' <<< "$1" 2>/dev/null || echo "? ?"
}

# One PHPStan run over config $1, its output printed. Returns PHPStan's exit
# status, or TIER_COULD_NOT_RUN when it exited 0 without a result line.
phpstan_config() {
    # --memory-limit is not optional locally. CI installs PHP through
    # setup-php, which leaves memory_limit uncapped; a stock local php.ini
    # caps it at 128M and PHPStan dies parsing the intl stubs. Without the
    # flag this tier reports FAIL for an environment reason and sends the
    # reader hunting a regression that is not there.
    local out rc
    echo "phpstan -c $1:"
    # shellcheck disable=SC2086
    out=$( $PHPSTAN_CMD analyse -c "$1" --no-progress --memory-limit=512M 2>&1 )
    rc=$?
    printf '%s\n' "$out"
    # A green exit with no output is not a clean analysis, it is an analysis
    # that never happened. The unit tier has a floor on its test count for the
    # same reason; this tier reported PASS for a whole run in which `php` on
    # PATH was a stub that echoed and exited 0, which is the worst possible
    # outcome for a check.
    if [ $rc -eq 0 ] && ! printf '%s' "$out" | grep -qE 'No errors|\[OK\]|Found [0-9]+ error'; then
        COULD_NOT_RUN_REASON="PHPStan exited 0 on $1 but printed no result line; the analysis did not run (is \`php\` on PATH the real interpreter?)"
        return $TIER_COULD_NOT_RUN
    fi
    return $rc
}

# The phpstan.neon.dist run. On a partial vendor its environmental errors
# are separated out: when they are all it found, it could not run.
phpstan_dist() {
    local rc
    phpstan_config phpstan.neon.dist
    rc=$?
    if [ $rc -ne 0 ] && [ $rc -ne $TIER_COULD_NOT_RUN ] && [ "$VENDOR_STATE" = partial ]; then
        local json split env other
        # shellcheck disable=SC2086
        json=$( $PHPSTAN_CMD analyse -c phpstan.neon.dist --no-progress --memory-limit=512M --error-format=json 2>/dev/null )
        split=$(phpstan_partial_vendor_split "$json" "$(changed_php_files)")
        env=${split%% *}; other=${split##* }
        if [ "$env" != "?" ] && [ "$other" -eq 0 ] && [ "$env" -gt 0 ]; then
            COULD_NOT_RUN_REASON="$env errors, all Symfony classes under cli/ that this partial vendor never delivered (and PHPStan's notices that it cannot ignore them), and no other findings; see references/sandbox-recovery.md"
            return $TIER_COULD_NOT_RUN
        fi
        if [ "$env" != "?" ] && [ "$env" -gt 0 ]; then
            FAIL_NOTE="$env environmental (Symfony under cli/ on a partial vendor), $other other; the $other are the findings to read"
        fi
    fi
    return $rc
}

phpstan_verdict() {
    case "$1" in
        0) echo passed ;;
        "$TIER_COULD_NOT_RUN") echo "did not run" ;;
        *) echo failed ;;
    esac
}

# CI runs two PHPStan steps (.github/workflows/php-lint.yml): the custom rules
# over the tree (phpstan.neon.dist) and level max over the files
# phpstan-strict.neon lists. The tier ran only the first, so a finding only
# the second reports read as PASS here and failed in CI. Either failing is a
# FAIL; otherwise either not running is a SKIP; neither stands in for the
# other.
run_phpstan() {
    local rc strict_rc dist_reason dist_note
    phpstan_dist
    rc=$?
    if [ ! -f phpstan-strict.neon ]; then
        [ $rc -eq 0 ] && PASS_NOTE="no phpstan-strict.neon in this tree; phpstan.neon.dist only"
        return $rc
    fi
    dist_reason=$COULD_NOT_RUN_REASON
    dist_note=$FAIL_NOTE
    COULD_NOT_RUN_REASON=""
    FAIL_NOTE=""
    phpstan_config phpstan-strict.neon
    strict_rc=$?
    if [ "$(phpstan_verdict $rc)" = failed ] || [ "$(phpstan_verdict $strict_rc)" = failed ]; then
        FAIL_NOTE="phpstan.neon.dist $(phpstan_verdict $rc), phpstan-strict.neon $(phpstan_verdict $strict_rc)${dist_note:+; $dist_note}"
        return 1
    fi
    if [ $rc -ne 0 ] || [ $strict_rc -ne 0 ]; then
        COULD_NOT_RUN_REASON="${dist_reason}${dist_reason:+${COULD_NOT_RUN_REASON:+; }}${COULD_NOT_RUN_REASON}"
        return $TIER_COULD_NOT_RUN
    fi
    return 0
}

# The PHP minor version CI pins for the unit job, read from the workflow so
# it cannot drift from what CI actually runs.
ci_php_version() {
    sed -nE "s/^[[:space:]]*php-version:[[:space:]]*['\"]?([0-9]+\.[0-9]+).*/\1/p" \
        "$ROOT/.github/workflows/php-unit.yml" 2>/dev/null | head -1
}

local_php_version() {
    php -r 'echo PHP_MAJOR_VERSION . "." . PHP_MINOR_VERSION;' 2>/dev/null
}

# True when `php` on PATH really runs PHP. A scratchpad bin/ can hold a stub
# from some earlier experiment — one that echoes and exits 0 — and putting
# that directory on PATH made every PHP tier "pass" over an empty run: the
# unit tier's floor on its test count was the only thing that noticed. This
# is the question all of them were really asking, asked once.
php_is_real() {
    [ "$(php -r 'echo 6 * 7;' 2>/dev/null)" = "42" ]
}

# Non-empty when the local interpreter is not the one CI tests on. Attached
# to a FAIL as a note so the reader can judge whether the failures are the
# interpreter (a newer PHP promotes deprecations) or the change. It never
# downgrades the verdict: the first version turned every non-zero exit on a
# non-CI PHP into SKIP, which would have hidden a real \$this->fail() behind
# "environmental". A reviewer caught that before it shipped.
interpreter_mismatch_reason() {
    local ci local_v
    ci=$(ci_php_version)
    local_v=$(local_php_version)
    [ -n "$ci" ] && [ -n "$local_v" ] || return 0
    [ "$ci" != "$local_v" ] || return 0
    echo "local PHP is $local_v, CI pins $ci (.github/workflows/php-unit.yml); if every failure above is a deprecation notice that is the interpreter, not the change, see references/sandbox-recovery.md"
}

# CI's false-green guard (.github/workflows/php-unit.yml): a collection-time
# die()/exit(0) aborts PHPUnit before any test runs, yet can exit 0. PHPUnit
# prints two summary forms, "OK (N tests, M assertions)" for a clean run and
# "Tests: N, Assertions: M, ..." otherwise; parse both. CI requires 600.
MIN_UNIT_TESTS="${P202_MIN_UNIT_TESTS:-600}"

phpunit_test_count() {
    local n
    n=$(printf '%s' "$1" | grep -oE 'OK \([0-9]+ test' | tail -1 | grep -oE '[0-9]+')
    if [ -z "$n" ]; then
        n=$(printf '%s' "$1" | grep -oE 'Tests: [0-9]+' | tail -1 | grep -oE '[0-9]+')
    fi
    echo "${n:-0}"
}

run_unit() {
    local out rc
    # Exactly CI's invocation (.github/workflows/php-unit.yml). The strict
    # phpunit.xml is for local development and promotes deprecations to
    # errors; running it here reported 16 failures on PHP 8.5 that CI, on
    # 8.3 with phpunit.ci.xml, never sees.
    # shellcheck disable=SC2086
    out=$( $PHPUNIT_CMD --configuration phpunit.ci.xml --exclude-group integration --no-coverage 2>&1 )
    rc=$?
    printf '%s\n' "$out"
    if [ $rc -ne 0 ]; then
        FAIL_NOTE=$(interpreter_mismatch_reason)
        if [ "$VENDOR_STATE" = partial ]; then
            # The suites that error on a partial vendor are documented in
            # references/sandbox-recovery.md; print what erred here grouped
            # by suite so the two lists can be compared, instead of a bare
            # FAIL that says the same thing on every run.
            local suites
            suites=$(printf '%s\n' "$out" | grep -oE '^[0-9]+\) Tests\\[A-Za-z]+' | sed -E 's/^[0-9]+\) Tests\\//' | sort | uniq -c | sort -rn | awk '{printf "%s(%s) ", $2, $1}')
            [ -n "$suites" ] && FAIL_NOTE="${FAIL_NOTE:+$FAIL_NOTE; }partial vendor; erroring suites: $suites(compare with references/sandbox-recovery.md)"
        fi
        return 1
    fi
    local count
    count=$(phpunit_test_count "$out")
    if [ "$count" -lt "$MIN_UNIT_TESTS" ]; then
        FAIL_NOTE="PHPUnit exited 0 but ran only $count tests (expected >= $MIN_UNIT_TESTS); the suite probably aborted during collection (a load-time die()/exit), which CI also treats as a failure"
        return 1
    fi
    return 0
}

# PHPUnit 10 exits 0 when every test it selected skipped itself, and the
# schema test skips when it cannot reach the database. "OK, but incomplete,
# skipped, or risky tests!" is not a pass of anything.
phpunit_ran_nothing() {
    printf '%s' "$1" | grep -qE 'No tests executed|Tests: 0,|Skipped: [1-9]'
}

# PSR12 as a ratchet. AGENTS.md asks for `phpcs --standard=PSR12 .`, CI does
# not run it, and the tree is nowhere near clean (api/v3 alone carries a few
# hundred findings), so a tier that fails on any finding would fail on every
# touch of a legacy file and be switched off within the week. This one fails
# only when a change makes a file worse than it was at the base (--since REF,
# else HEAD); a file new since the base must be clean.
# Turns one phpcs run into "ERRORS WARNINGS", or "?" when phpcs did not
# actually analyse the file. Neither the exit code nor the summary report
# can carry that distinction, and both were tried:
#
#   - The exit code is not the documented bitmask (1 errors, 2 warnings, 3
#     both). PHP_CodeSniffer 3.13 exits 2 for errors, 1 for warnings only,
#     and 3 for a missing file OR an unknown standard. Reading 3 as "tool
#     failure" would have skipped the ratchet for a file with both.
#   - --report=summary prints nothing at all for a clean file, exit 0 --
#     byte for byte what a stub interpreter or a phar that failed to boot
#     produces. Executed, not assumed: a clean file really does emit zero
#     bytes, so a floor written against that report either passes stubs or
#     rejects clean files. There is no third reading.
#
# --report=json has the property the floor needs: a run that analysed
# anything prints a totals object, zeros included, and a run that did not
# prints no JSON whatever its exit code. Anything without totals is "?",
# which must never be read as 0 (CLAUDE.md error pattern #11).
phpcs_counts_from_run() { # $1 = exit code (unused; see above), $2 = output
    local totals e w
    totals=$(printf '%s' "$2" | sed -n 's/.*"totals"[[:space:]]*:[[:space:]]*{\([^}]*\)}.*/\1/p' | head -1)
    e=$(printf '%s' "$totals" | sed -n 's/.*"errors"[[:space:]]*:[[:space:]]*\([0-9][0-9]*\).*/\1/p')
    w=$(printf '%s' "$totals" | sed -n 's/.*"warnings"[[:space:]]*:[[:space:]]*\([0-9][0-9]*\).*/\1/p')
    if [ -n "$e" ] && [ -n "$w" ]; then
        echo "$e $w"
    else
        echo "?"
    fi
}

phpcs_counts_file() {
    local out rc
    # </dev/null is load-bearing. PHP_CodeSniffer reads standard input when it
    # is not a terminal, even with a file argument, so inside the file loop in
    # run_phpcs it swallowed the rest of the here-string: the tier examined the
    # FIRST changed file, reported "1 file(s) examined", and passed. The count
    # check at the end of run_phpcs is the backstop for the same shape.
    # shellcheck disable=SC2086
    out=$( $PHPCS_CMD -d memory_limit=512M --standard=PSR12 --report=json "$1" 2>&1 </dev/null )
    rc=$?
    phpcs_counts_from_run "$rc" "$out"
}

# The path at the base (--since REF, else HEAD) to ratchet $1 against. A
# path that exists at the base is its own baseline. A path that does not
# may still be a rename: git's rename detection covers a staged move (with
# or without edits), and an exact content match against a deleted path
# covers an unstaged plain move. With neither, the file is new and must be
# clean. The first version treated every path absent from HEAD as new, so
# moving a legacy file failed the ratchet on every finding it already had.
phpcs_baseline_path() {
    local f="$1" old blob d base="${DIFF_BASE:-HEAD}"
    if git cat-file -e "$base:$f" 2>/dev/null; then
        echo "$f"
        return
    fi
    old=$(git diff -M50 --name-status "$base" 2>/dev/null | awk -F'\t' -v f="$f" '$1 ~ /^R/ && $3 == f { print $2; exit }')
    if [ -n "$old" ]; then
        echo "$old"
        return
    fi
    blob=$(git hash-object "$f" 2>/dev/null) || return 0
    git diff --name-only --diff-filter=D "$base" 2>/dev/null | while IFS= read -r d; do
        if [ "$(git rev-parse "$base:$d" 2>/dev/null)" = "$blob" ]; then
            echo "$d"
            break
        fi
    done
}

phpcs_counts_at_head() {
    local out rc
    # shellcheck disable=SC2086
    out=$( git show "${DIFF_BASE:-HEAD}:$1" 2>/dev/null | $PHPCS_CMD -d memory_limit=512M --standard=PSR12 --report=json --stdin-path="$1" - 2>&1 )
    rc=$?
    phpcs_counts_from_run "$rc" "$out"
}

run_phpcs() {
    local files f base head wt he hw we ww worse=0 examined=0
    files=$(changed_php_files)
    if [ -z "$files" ]; then
        COULD_NOT_RUN_REASON="no new or modified .php files, so nothing was examined"
        return $TIER_COULD_NOT_RUN
    fi
    # Descriptor 3, not stdin. `</dev/null` on the one helper that was caught
    # consuming the list fixes that helper; this fixes the loop, so the next
    # command added inside it cannot re-create the bug. Two more already run
    # here (phpcs_baseline_path shells out to git four times,
    # phpcs_counts_at_head pipes into phpcs) and were safe only by accident.
    while IFS= read -r f <&3; do
        [ -f "$f" ] || continue
        examined=$((examined + 1))
        wt=$(phpcs_counts_file "$f")
        base=$(phpcs_baseline_path "$f")
        if [ -n "$base" ]; then
            head=$(phpcs_counts_at_head "$base")
        else
            head="0 0"
        fi
        if [ "$wt" = "?" ] || [ "$head" = "?" ]; then
            COULD_NOT_RUN_REASON="phpcs did not analyse $f (no report; unknown standard, missing file or out of memory?)"
            return $TIER_COULD_NOT_RUN
        fi
        we=${wt%% *}; ww=${wt##* }; he=${head%% *}; hw=${head##* }
        # Errors and warnings ratchet independently: AGENTS.md's
        # `phpcs --standard=PSR12 .` fails on either, so a new file may not
        # introduce warnings any more than errors.
        if [ "$we" -gt "$he" ] || [ "$ww" -gt "$hw" ]; then
            printf 'phpcs: %s: %s errors / %s warnings, was %s / %s at %s%s\n' "$f" "$we" "$ww" "$he" "$hw" "${DIFF_BASE:-HEAD}" "${base:+ ($base)}"
            if [ -z "$base" ]; then
                printf 'phpcs: %s has no baseline at %s; if it is a renamed legacy file with edits, stage the rename (git add -A) so it can be matched\n' "$f" "${DIFF_BASE:-HEAD}"
            fi
            worse=$((worse + 1))
        elif [ "$we" -gt 0 ] || [ "$ww" -gt 0 ]; then
            printf 'phpcs: %s: %s pre-existing errors / %s warnings, none added\n' "$f" "$we" "$ww"
        fi
    done 3<<< "$files"
    # A change consisting only of deletions lists files that no longer
    # exist; the loop above skips them and examines nothing. That is not a
    # pass of anything.
    if [ "$examined" -eq 0 ]; then
        COULD_NOT_RUN_REASON="every changed .php file has been deleted, so nothing was examined"
        return $TIER_COULD_NOT_RUN
    fi
    # Every changed file that still exists must have been looked at. A loop
    # that stops early still reaches this line with a plausible count and a
    # clean verdict, which is the worst way for a check to fail.
    local expected
    expected=$(existing_changed_php_files | wc -l | tr -d ' ')
    if [ "$examined" -ne "$expected" ]; then
        COULD_NOT_RUN_REASON="examined $examined of $expected changed .php files; the loop stopped early (a command inside it consuming stdin?)"
        return $TIER_COULD_NOT_RUN
    fi
    printf 'phpcs: %s file(s) examined, %s made worse\n' "$examined" "$worse"
    [ "$worse" -eq 0 ]
}

# Output that MIGHT mean the host toolchain is broken. A genuine Go compile
# error names a repo file and line (./cmd/foo.go:12:3) and never matches. A
# cgo or linker failure matches, but that output is ambiguous: a host whose
# Xcode tools do not match the installed Go produces it for every package,
# and so does a change that adds bad C or links a library that is not there.
# The text cannot tell those apart, so this is only the trigger for the
# probe below; the verdict comes from the probe. The first version treated a
# match as proof and would have reported a change that broke the build as
# SKIP with exit 0.
go_env_broken() {
    printf '%s' "$1" | grep -qE 'missing LC_UUID|__cgo_|clang: error|(^|[[:space:]])ld: |cannot find -l|no export data|running cc failed|(^|[[:space:]])cgo: |runtime/cgo: '
}

# Settles the ambiguity by execution: build AND RUN a known-good test binary
# that imports net, with the same toolchain (GOTOOLCHAIN included), in a temp
# module that shares nothing with the change. That is the shape the real
# suite has: net pulls in cgo on darwin, and the failure this branch started
# from was a dyld abort ("missing LC_UUID") when the test binary *ran*, not
# when it built. The first probe only built a trivial cgo program, which
# links fine under a toolchain whose test binaries cannot run, and so blamed
# the change for a host problem. If this probe fails, the host cannot run
# test binaries under this toolchain and the tier could not run; if it
# succeeds, whatever failed in go-cli is the change.
host_go_toolchain_broken() {
    local dir rc
    dir=$(mktemp -d) || return 0
    # Two shapes, because each misses what the other catches. A trivial
    # `import "C"` program exercises the C compiler, which a change adding
    # real C needs; but it forces external linking, whose output carries the
    # load command dyld wants, so it runs even on a host where the internally
    # linked test binaries of the real suite abort. A net-importing test with
    # no explicit cgo reproduces that second shape exactly, and never invokes
    # the C compiler because the runtime's cgo support ships precompiled.
    # The host is broken if either fails.
    printf 'module p202cgo\n\ngo 1.22\n' > "$dir/go.mod"
    printf 'package main\n\nimport "C"\n\nfunc main() {}\n' > "$dir/main.go"
    ( cd "$dir" && PATH="$(dirname "$GO_BIN"):$PATH" "$GO_BIN" build -o /dev/null . >/dev/null 2>&1 )
    rc=$?
    if [ $rc -eq 0 ]; then
        rm -f "$dir/main.go"
        printf 'module p202probe\n\ngo 1.22\n' > "$dir/go.mod"
        printf 'package p202probe\n' > "$dir/probe.go"
        printf 'package p202probe\n\nimport (\n\t"net"\n\t"testing"\n)\n\nfunc TestProbe(t *testing.T) { _ = net.IPv4len }\n' > "$dir/probe_test.go"
        ( cd "$dir" && PATH="$(dirname "$GO_BIN"):$PATH" "$GO_BIN" test . >/dev/null 2>&1 )
        rc=$?
    fi
    rm -rf "$dir"
    [ $rc -ne 0 ]
}

# The Go minor version CI pins for go-cli, read from the workflow.
ci_go_version() {
    sed -nE "s/^[[:space:]]*go-version:[[:space:]]*['\"]?([0-9]+\.[0-9]+).*/\1/p" \
        "$ROOT/.github/workflows/go-cli.yml" 2>/dev/null | head -1
}

local_go_version() {
    "$GO_BIN" env GOVERSION 2>/dev/null | sed -nE 's/^go([0-9]+\.[0-9]+).*/\1/p'
}

# The `go 1.22` directive gates language features, not the standard library:
# a module that imports a package added in a later release builds on a newer
# local Go and fails on CI's. So when the local minor differs from the one
# go-cli.yml pins, the Go tiers run CI's toolchain instead, fetched through
# GOTOOLCHAIN (the latest patch of CI's minor, resolved from the toolchain
# module). A PASS then means what CI's PASS means. If that toolchain cannot
# be resolved or fetched, the tier is SKIP: the first version attached a
# caveat to a PASS, and a reviewer pointed out that a PASS with a caveat
# still exits 0, which is the false green with a footnote.
go_version_mismatch_note() {
    local ci local_v
    ci=$(ci_go_version)
    local_v=$(local_go_version)
    [ -n "$ci" ] && [ -n "$local_v" ] || return 0
    [ "$ci" != "$local_v" ] || return 0
    echo "local Go is $local_v, CI pins $ci (.github/workflows/go-cli.yml)"
}

# True when the local Go minor is at least CI's, or either is unknown.
go_local_is_at_least_ci() {
    local ci local_v
    ci=$(ci_go_version)
    local_v=$(local_go_version)
    [ -n "$ci" ] && [ -n "$local_v" ] || return 0
    [ "${local_v%%.*}" -gt "${ci%%.*}" ] && return 0
    [ "${local_v%%.*}" -eq "${ci%%.*}" ] && [ "${local_v#*.}" -ge "${ci#*.}" ]
}

# The GOTOOLCHAIN value that makes the local go run CI's minor, or nothing
# when the local go already is CI's. Prints "?" when the minors differ but
# no toolchain for CI's minor can be resolved.
ci_go_toolchain() {
    local ci local_v latest
    ci=$(ci_go_version)
    local_v=$(local_go_version)
    [ -n "$ci" ] && [ -n "$local_v" ] || return 0
    [ "$ci" != "$local_v" ] || return 0
    latest=$( "$GO_BIN" list -m -versions golang.org/toolchain 2>/dev/null | tr ' ' '\n' | grep -oE "go${ci//./\\.}\.[0-9]+" | sort -t. -k3,3n | tail -1 )
    echo "${latest:-?}"
}

# Exports GOTOOLCHAIN for the calling tier when CI's toolchain is needed
# and available. Returns 1, with COULD_NOT_RUN_REASON set, when it is
# needed and not available. Sets PASS_NOTE so a PASS says which go ran.
use_ci_go_toolchain() {
    local tc
    tc=$(ci_go_toolchain)
    [ -n "$tc" ] || return 0
    if [ "$tc" = "?" ] || ! GOTOOLCHAIN="$tc" "$GO_BIN" version >/dev/null 2>&1; then
        COULD_NOT_RUN_REASON="$(go_version_mismatch_note); CI's toolchain could not be resolved or fetched (no network or proxy?), and a PASS on a different Go would not mean CI passes"
        return 1
    fi
    local local_v
    local_v=$(local_go_version)
    export GOTOOLCHAIN="$tc"
    PASS_NOTE="ran under CI's $tc via GOTOOLCHAIN (local go is $local_v)"
    return 0
}

# The committed module graph must load before anything is attributed to the
# change. On a fresh or network-restricted checkout with an empty module
# cache, `go vet` fails while downloading the existing dependencies, having
# compiled nothing of this repository; that is the environment, not the code.
# Only a fetch that the environment prevented counts, and the environment
# is judged on the committed module graph, not the working tree's. Two
# earlier versions got this wrong in the same direction: the first reported
# any `go list -m all` failure as SKIP (a malformed go.mod is the change's
# fault); the second required a network signature, which a requirement the
# change itself added also produces, since go tries to fetch it. So the
# probe loads HEAD's go.mod and go.sum in a temp dir. If the baseline graph
# loads, the environment can fetch and whatever failed is the change; if the
# baseline fails with a network signature, nothing of this repository could
# have been compiled here.
go_modules_unavailable() {
    local dir out rc
    ( cd go-cli && PATH="$(dirname "$GO_BIN"):$PATH" "$GO_BIN" list -m all >/dev/null 2>&1 ) && return 1
    dir=$(mktemp -d) || return 1
    git show HEAD:go-cli/go.mod > "$dir/go.mod" 2>/dev/null || { rm -rf "$dir"; return 1; }
    git show HEAD:go-cli/go.sum > "$dir/go.sum" 2>/dev/null || true
    out=$( cd "$dir" && PATH="$(dirname "$GO_BIN"):$PATH" "$GO_BIN" list -m all 2>&1 >/dev/null )
    rc=$?
    rm -rf "$dir"
    [ $rc -ne 0 ] && printf '%s' "$out" | grep -qE 'proxy\.golang\.org|GOPROXY|module lookup disabled|dial tcp|no such host|connection refused|i/o timeout|TLS handshake|Forbidden|Service Unavailable'
}

run_go() {
    local out rc godir gofmt_bin unformatted
    godir=$(dirname "$GO_BIN")
    # CI's first gate (.github/workflows/go-cli.yml). It needs no module
    # cache, network or particular toolchain, so it runs before the
    # toolchain switch and the availability check, either of which can SKIP.
    gofmt_bin="$("$GO_BIN" env GOROOT 2>/dev/null)/bin/gofmt"
    local gofmt_rc gofmt_err errf deferred_parse="" gofmt_ran=""
    if [ -x "$gofmt_bin" ]; then
        gofmt_ran=1
        # stdout (listed files) and stderr (parse errors) kept apart: a
        # listing is FAIL outright, a parse error may be a version gap. gofmt
        # 1.22.12 and 1.27.1 list identical files over both releases' source
        # trees (measured 2026-10-04); the FAIL note names any version gap.
        if ! errf=$(mktemp); then
            COULD_NOT_RUN_REASON="mktemp failed; gofmt's diagnostics could not be captured"
            return $TIER_COULD_NOT_RUN
        fi
        unformatted=$( cd go-cli && "$gofmt_bin" -l . 2>"$errf" )
        gofmt_rc=$?
        gofmt_err=$(cat "$errf"); rm -f "$errf"
        if [ -n "$unformatted" ]; then
            printf 'gofmt would reformat:\n%s\n' "$unformatted"
            FAIL_NOTE="gofmt -l lists $(printf '%s\n' "$unformatted" | grep -c .) file(s); CI's Go workflow fails on this before vet or test"
            local gap
            gap=$(go_version_mismatch_note)
            [ -z "$gap" ] || FAIL_NOTE="$FAIL_NOTE ($gap; the listing is the local gofmt's)"
            return 1
        fi
        if [ $gofmt_rc -ne 0 ]; then
            # A parse failure is a verdict only when the local Go is at least
            # CI's minor; an older one may reject newer syntax, so CI's gofmt
            # decides after the switch.
            if go_local_is_at_least_ci; then
                printf 'gofmt failed:\n%s\n' "$gofmt_err"
                FAIL_NOTE="gofmt exited $gofmt_rc, which means a file it could not parse; CI's Go workflow fails on this before vet or test"
                return 1
            fi
            deferred_parse="$gofmt_err"
        fi
    fi
    local tc_before="${GOTOOLCHAIN:-}" switched=""
    if ! use_ci_go_toolchain; then
        if [ -n "$deferred_parse" ]; then
            COULD_NOT_RUN_REASON="the local gofmt (older than CI's Go) could not parse a file, and CI's toolchain could not be fetched to ask its gofmt; a syntax error and a version gap look the same from here"
        fi
        return $TIER_COULD_NOT_RUN
    fi
    [ "${GOTOOLCHAIN:-}" = "$tc_before" ] || switched=1
    # CI's gofmt runs after a switch, on a deferred parse error, or when the
    # local toolchain ships no gofmt. GOROOT is re-resolved because
    # GOTOOLCHAIN points it at the fetched toolchain; with no switch and no
    # gofmt nothing runs and the tier ends as SKIP below.
    if [ -n "$deferred_parse" ] || [ -z "$gofmt_ran" ] || [ -n "$switched" ]; then
        local gofmt_was_local="$gofmt_ran"
        gofmt_bin="$("$GO_BIN" env GOROOT 2>/dev/null)/bin/gofmt"
        if [ -x "$gofmt_bin" ]; then
            gofmt_ran=1
            unformatted=$( cd go-cli && "$gofmt_bin" -l . 2>&1 )
            gofmt_rc=$?
            if [ $gofmt_rc -ne 0 ] || [ -n "$unformatted" ]; then
                printf 'gofmt (CI toolchain %s):\n%s\n' "${GOTOOLCHAIN:-}" "$unformatted"
                if [ -n "$deferred_parse" ]; then
                    FAIL_NOTE="gofmt under CI's ${GOTOOLCHAIN:-toolchain} rejects a file the local gofmt also rejected; CI's Go workflow fails on this before vet or test"
                elif [ -n "$gofmt_was_local" ]; then
                    FAIL_NOTE="gofmt under CI's ${GOTOOLCHAIN:-toolchain} rejects a file the local gofmt accepted; CI's Go workflow fails on this before vet or test"
                else
                    FAIL_NOTE="gofmt under CI's ${GOTOOLCHAIN:-toolchain} rejects a file (the local toolchain ships no gofmt to ask); CI's Go workflow fails on this before vet or test"
                fi
                unset GOTOOLCHAIN
                return 1
            fi
        fi
    fi
    if go_modules_unavailable; then
        COULD_NOT_RUN_REASON="the committed Go module graph could not be loaded (empty module cache with no network or proxy?); nothing of this repository was compiled"
        return $TIER_COULD_NOT_RUN
    fi
    out=$( cd go-cli && PATH="$godir:$PATH" "$GO_BIN" vet ./... 2>&1 )
    rc=$?
    printf '%s\n' "$out"
    if [ $rc -ne 0 ] && go_env_broken "$out" && host_go_toolchain_broken; then
        COULD_NOT_RUN_REASON="the host cannot build or run a trivial net-importing test under ${GOTOOLCHAIN:-the local go} (probe failed); nothing of this repository was vetted"
        unset GOTOOLCHAIN
        return $TIER_COULD_NOT_RUN
    fi
    if [ $rc -ne 0 ]; then
        go_env_broken "$out" && FAIL_NOTE="output mentions the C toolchain, but a net-importing test builds and runs on this host, so the failure is in the change"
        unset GOTOOLCHAIN
        return 1
    fi
    out=$( cd go-cli && PATH="$godir:$PATH" "$GO_BIN" test ./... 2>&1 )
    rc=$?
    printf '%s\n' "$out"
    if [ $rc -ne 0 ] && go_env_broken "$out" && host_go_toolchain_broken; then
        # vet passed, so say so: the reader learns what did run here.
        COULD_NOT_RUN_REASON="go vet passed under ${GOTOOLCHAIN:-the local go}, but this host cannot run test binaries under it (probe failed the same way); \`go test\` did not run this code"
        unset GOTOOLCHAIN
        return $TIER_COULD_NOT_RUN
    fi
    if [ $rc -ne 0 ] && go_env_broken "$out"; then
        FAIL_NOTE="output mentions the C toolchain, but a net-importing test builds and runs on this host, so the failure is in the change"
    fi
    if [ $rc -ne 0 ]; then
        unset GOTOOLCHAIN
        return 1
    fi

    # An empty HOME catches flag checks that only pass because this machine
    # has a CLI config. CI has none. Go's caches and GOENV default to paths
    # under HOME, so they are resolved first and passed through: only the
    # CLI's config home is isolated.
    local tmp_home gopath gomodcache gocache goenv_file
    goenv_file=$("$GO_BIN" env GOENV 2>/dev/null)
    gopath=$("$GO_BIN" env GOPATH 2>/dev/null)
    gomodcache=$("$GO_BIN" env GOMODCACHE 2>/dev/null)
    gocache=$("$GO_BIN" env GOCACHE 2>/dev/null)
    if ! tmp_home=$(mktemp -d); then
        COULD_NOT_RUN_REASON="mktemp -d failed, so HOME could not be isolated for the empty-HOME run; vet and test passed under ${GOTOOLCHAIN:-the local go}"
        unset GOTOOLCHAIN
        return $TIER_COULD_NOT_RUN
    fi
    printf 'empty-HOME run:\n'
    out=$( cd go-cli && HOME="$tmp_home" GOENV="$goenv_file" GOPATH="$gopath" GOMODCACHE="$gomodcache" GOCACHE="$gocache" PATH="$godir:$PATH" "$GO_BIN" test ./cmd/... 2>&1 )
    rc=$?
    rm -rf "$tmp_home"
    printf '%s\n' "$out"
    if [ $rc -ne 0 ] && go_env_broken "$out" && host_go_toolchain_broken; then
        COULD_NOT_RUN_REASON="the host Go toolchain cannot build a trivial cgo program (probe failed) during the empty-HOME run"
        return $TIER_COULD_NOT_RUN
    fi
    local ran_under="${GOTOOLCHAIN:-the local go}"
    unset GOTOOLCHAIN
    [ $rc -eq 0 ] || return $rc
    if [ -z "$gofmt_ran" ]; then
        # CI's formatting gate never ran, so this is not a PASS.
        COULD_NOT_RUN_REASON="vet and test passed under $ran_under, including the empty-HOME run, but no gofmt was found beside $GO_BIN (GOROOT/bin/gofmt) and no toolchain switch supplied one, so CI's formatting gate was not mirrored"
        return $TIER_COULD_NOT_RUN
    fi
    return 0
}

# Output that MIGHT mean golangci-lint cannot run on this host. As with the
# Go tier, the text is ambiguous: a golangci-lint built against a different
# Go fails to load every package, and so does a change that imports a
# package that does not exist. Which strings appear even varies by
# golangci-lint version (2.1.6 prints "could not load export data" for a bad
# import; 2.13 prints "typecheck" and "no required module"). So this is the
# trigger only; the probe decides.
golangci_env_broken() {
    printf '%s' "$1" | grep -qE 'Running error:|context loading failed|could not load export data|Failed to discover go env'
}

# Lint a known-good module with the same golangci-lint and the same go. If
# that fails, the host cannot run the linter at all; if it succeeds, whatever
# failed in go-cli is the change.
host_golangci_broken() {
    local dir rc
    dir=$(mktemp -d) || return 0
    printf 'module p202probe\n\ngo 1.22\n' > "$dir/go.mod"
    printf 'package main\n\nfunc main() {}\n' > "$dir/main.go"
    ( cd "$dir" && PATH="$(dirname "$GO_BIN"):$PATH" golangci-lint run ./... >/dev/null 2>&1 )
    rc=$?
    rm -rf "$dir"
    [ $rc -ne 0 ]
}

run_golangci() {
    local out rc godir
    use_ci_go_toolchain || return $TIER_COULD_NOT_RUN
    if go_modules_unavailable; then
        COULD_NOT_RUN_REASON="the committed Go module graph could not be loaded (empty module cache with no network or proxy?); golangci-lint cannot type-check without it"
        return $TIER_COULD_NOT_RUN
    fi
    # golangci-lint shells out to `go env`, so the PATH it inherits decides
    # whether it can start at all.
    godir=$(dirname "$GO_BIN")
    out=$( cd go-cli && PATH="$godir:$PATH" golangci-lint run ./... 2>&1 )
    rc=$?
    printf '%s\n' "$out"
    if [ $rc -ne 0 ] && golangci_env_broken "$out" && host_golangci_broken; then
        COULD_NOT_RUN_REASON="golangci-lint cannot lint a trivial module on this host (probe failed): toolchain mismatch or go wrapper; not a finding about this code"
        return $TIER_COULD_NOT_RUN
    fi
    if [ $rc -ne 0 ] && golangci_env_broken "$out"; then
        FAIL_NOTE="output mentions package loading, but golangci-lint lints a trivial module on this host, so the failure is in the change"
    fi
    unset GOTOOLCHAIN
    return $rc
}

run_schema() {
    local out rc
    # CI's invocation (.github/workflows/php-integration.yml).
    # shellcheck disable=SC2086
    out=$( $PHPUNIT_CMD --configuration phpunit.ci.xml --group integration --no-coverage tests/Schema/ 2>&1 )
    rc=$?
    printf '%s\n' "$out"
    # Only a run PHPUnit itself called successful can be "ran nothing". A
    # non-zero exit means at least one test failed, and a failure next to a
    # skip is still a failure: the first version checked the summary before
    # the exit status and would have reported SKIP for a run in which the
    # scanner test failed while the database test skipped.
    if [ $rc -eq 0 ] && phpunit_ran_nothing "$out"; then
        COULD_NOT_RUN_REASON="the schema tests skipped themselves ($(printf '%s' "$out" | grep -oE 'Tests: [0-9]+.*|No tests executed' | tail -1)); is P202_TEST_DB_HOST reachable?"
        return $TIER_COULD_NOT_RUN
    fi
    if [ $rc -ne 0 ] && phpunit_ran_nothing "$out"; then
        FAIL_NOTE="some schema tests also skipped themselves (is P202_TEST_DB_HOST reachable?), but at least one failed and that is the verdict"
    fi
    return $rc
}

run_patterns() {
    # check-code-patterns.sh exits 0 immediately when it has no PHP to look
    # at. Reporting that as PASS would claim a verification that never looked
    # at anything, which is the conflation this whole script exists to
    # prevent. The selection here must match the hook's own, tracked changes
    # plus untracked files, or this guard skips a tier the hook would have
    # run: the first version of this guard did exactly that, and a reviewer
    # caught it two commits after the same bug was fixed in the hook.
    if [ -z "$(existing_changed_php_files)" ]; then
        COULD_NOT_RUN_REASON="no new or modified .php files still exist, so no lines were examined"
        if [ -n "$DIFF_BASE" ]; then
            COULD_NOT_RUN_REASON="$COULD_NOT_RUN_REASON (compared against $DIFF_BASE)"
        else
            # Said explicitly because this skip is what a clean tree looks
            # like, and a scope report full of skips reads like a verification
            # to anyone who does not know the selection was empty.
            COULD_NOT_RUN_REASON="$COULD_NOT_RUN_REASON; nothing is uncommitted, so pass --since <ref> to select on a change that is already committed"
        fi
        return $TIER_COULD_NOT_RUN
    fi
    # The hook that ships next to this script, when that differs from the
    # tree's copy. Run from a worktree of another branch, the tree's copy is
    # whatever that branch has, which a field report found to be the old
    # one; the ladder and its hook are versioned together.
    local hook="scripts/check-code-patterns.sh"
    if [ -n "${SELF:-}" ] && [ -x "$SELF/../../../../scripts/check-code-patterns.sh" ]; then
        hook="$SELF/../../../../scripts/check-code-patterns.sh"
    fi
    "$hook"
    local rc=$?
    # The Stop hook uses exit 2 for "violations found".
    [ $rc -eq 0 ] && return 0
    return 1
}

# CI's workflow gate (.github/workflows/scripts-lint.yml, actionlint job):
# invalid action inputs, unknown contexts, workflow syntax, and every action
# pinned to a commit SHA (scripts/check-action-pins.sh; actionlint accepts
# @v4). A workflow-only change previously selected nothing that could see
# any of that, and one such change on this branch was rejected by CI for an
# input that did not exist in the action version named.
run_actionlint() {
    actionlint || return 1
    if [ ! -x scripts/check-action-pins.sh ]; then
        echo "scripts/check-action-pins.sh is missing or not executable; CI's actionlint job runs it"
        return 1
    fi
    scripts/check-action-pins.sh
}

# Mirrors the Swift SDK job. Selected only for changes under
# sdk/ios-attribution/; SKIP with the toolchain hint when swift is absent.
run_swift() {
    ( cd sdk/ios-attribution && swift build && swift test )
}

# Mirrors the Android SDK job: the platform-free core and every
# cross-language vector it runs. Selected for changes under
# sdk/android-attribution/ and tests/fixtures/app-sdk-contract/ (a vector
# edit is a change to what the Kotlin suite asserts). Gradle exits 0 when
# no test ran, so the tier counts the results and fails below a floor.
MIN_KOTLIN_TESTS=30
run_kotlin() {
    local results=sdk/android-attribution/core/build/test-results/test
    rm -rf "$results"
    "${P202_GRADLE:-gradle}" -p sdk/android-attribution --no-daemon -q -Pp202.android=false :core:test || return 1
    local ran
    ran=$(cat "$results"/*.xml 2>/dev/null | grep -o '<testsuite [^>]*' \
        | sed -E 's/.* tests="([0-9]+)" skipped="([0-9]+)".*/\1 \2/' | awk '{n += $1 - $2} END {print n + 0}')
    if [ "$ran" -lt "$MIN_KOTLIN_TESTS" ]; then
        FAIL_NOTE="Gradle exited 0 but $ran tests ran (expected >= $MIN_KOTLIN_TESTS); the suite did not run"
        return 1
    fi
    PASS_NOTE="$ran tests ran"
    return 0
}

# Mirrors the OpenAPI spec job (.github/workflows/openapi.yml): the spec
# parses as YAML with no key given twice in one mapping. The PHP tests that
# pair the spec with the router read it line by line, so a description that
# made the whole file unparseable for every OpenAPI tool left every one of
# them green, and nothing else in this ladder read it.
run_openapi() {
    python3 scripts/check-openapi-yaml.py docs/openapi.yaml
}

# ------------------------------------------------- tiers from the diff

tiers_from_diff() {
    local files tiers="syntax patterns"
    # Untracked files must be included. A brand-new .php file is invisible to
    # `git diff`, so without this the phpstan and unit tiers are silently
    # dropped and the scope report still reads clean -- error pattern #10
    # rebuilt inside the tool that exists to prevent it.
    files=$(
        if [ -n "$DIFF_BASE" ]; then
            git diff --name-only "$DIFF_BASE" 2>/dev/null
        else
            git diff --name-only HEAD 2>/dev/null
            git diff --name-only --cached 2>/dev/null
        fi
        git ls-files --others --exclude-standard 2>/dev/null
    )
    if [ -z "$files" ]; then
        echo "$tiers"
        return
    fi
    echo "$files" | grep -q '\.php$'                    && tiers="$tiers phpstan phpcs unit"
    # CI's PHPStan job also runs when only a config changes (php-lint.yml).
    echo "$files" | grep -qE '^phpstan[^/]*\.neon(\.dist)?$' && tiers="$tiers phpstan"
    echo "$files" | grep -q '^go-cli/'                  && tiers="$tiers go golangci"
    # 202-config/Database/Tables/*.php hold the CREATE TABLE definitions the
    # installer runs, and 202-config/migrations/ the ALTERs; neither has
    # "schema" in its path, which is how the first version of this line
    # missed the repository's primary schema-edit path.
    # api/v3 is where StaticSqlSchemaTest scans for SQL literals to prepare
    # against the schema, so a query change there is a schema change.
    echo "$files" | grep -qE '^(202-config/(Database|migrations)/|tests/Schema/|api/v3/)' && tiers="$tiers schema"
    echo "$files" | grep -qE '^\.github/workflows/.*\.ya?ml$' && tiers="$tiers actionlint"
    echo "$files" | grep -q '^sdk/ios-attribution/'         && tiers="$tiers swift"
    echo "$files" | grep -qE '^(sdk/android-attribution/|tests/fixtures/app-sdk-contract/)' && tiers="$tiers kotlin"
    echo "$files" | grep -q '\.sql$'                    && tiers="$tiers schema"
    echo "$files" | grep -qE '^(docs/openapi\.yaml|scripts/check-openapi-yaml\.py)$' && tiers="$tiers openapi"
    echo "$tiers" | tr ' ' '\n' | awk 'NF' | sort -u | tr '\n' ' '
}

# ------------------------------------------------------------- dispatch

case "$MODE" in
    plan)    tiers_from_diff | tr ' ' '\n' | awk 'NF'; exit 0 ;;
    changed) TIERS=$(tiers_from_diff) ;;
    *)       TIERS="${SELECTED:-$ALL_TIERS}" ;;
esac

echo "Prosper202 verification ladder"
echo "repo:   $ROOT"
echo "vendor: $VENDOR_STATE"
[ "$VENDOR_STATE" = partial ] && echo "        partial vendor: see .claude/skills/p202-verify/references/sandbox-recovery.md"
echo

if [ "$MODE" = probe ]; then
    printf '%-10s %-11s %s\n' TIER AVAILABLE REASON
    for t in $ALL_TIERS; do
        r=$(reason_for "$t")
        if [ -z "$r" ]; then
            printf '%-10s %-11s\n' "$t" yes
        else
            printf '%-10s %-11s %s\n' "$t" no "$r"
        fi
    done
    echo
    echo "Not scripted: live end-to-end, agent eval. Do these by hand (SKILL.md tiers 13-14)."
    exit 0
fi

RESULTS=""
FAILED=0

for t in $TIERS; do
    case " $ALL_TIERS " in
        *" $t "*) ;;
        *) echo "unknown tier: $t" >&2; exit 2 ;;
    esac

    r=$(reason_for "$t")
    if [ -n "$r" ]; then
        RESULTS="${RESULTS}${t}|SKIP|${r}"$'\n'
        echo "--- $t: SKIP ($r)"
        continue
    fi

    echo "--- $t: running"
    COULD_NOT_RUN_REASON=""
    FAIL_NOTE=""
    PASS_NOTE=""
    "run_$t"
    rc=$?
    if [ $rc -eq 0 ]; then
        RESULTS="${RESULTS}${t}|PASS|${PASS_NOTE}"$'\n'
        echo "--- $t: PASS${PASS_NOTE:+ ($PASS_NOTE)}"
    elif [ $rc -eq $TIER_COULD_NOT_RUN ]; then
        # Never counted as a pass and never counted as a failure.
        RESULTS="${RESULTS}${t}|SKIP|${COULD_NOT_RUN_REASON:-could not run}"$'\n'
        echo "--- $t: SKIP (${COULD_NOT_RUN_REASON:-could not run})"
    else
        RESULTS="${RESULTS}${t}|FAIL|${FAIL_NOTE}"$'\n'
        FAILED=1
        echo "--- $t: FAIL${FAIL_NOTE:+ ($FAIL_NOTE)}"
    fi
    echo
done

echo
echo "Scope report"
echo "------------"
printf '%s' "$RESULTS" | while IFS='|' read -r tier verdict note; do
    [ -n "$tier" ] || continue
    if [ -n "$note" ]; then
        printf '  %-10s %-5s %s\n' "$tier" "$verdict" "$note"
    else
        printf '  %-10s %s\n' "$tier" "$verdict"
    fi
done

cat <<'EOF'

Not covered by this script:
  live      stand up an instance, drive the path a user would take
  agent     add and run a case under tests/fixtures/agent-eval/cases/
  ci        a workflow still in_progress has not passed; read the run

Report the lines above verbatim. Do not write "tests pass".
EOF

exit $FAILED
