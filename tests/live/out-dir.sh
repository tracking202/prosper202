#!/bin/bash
# Sourced by a pass: `p202_out_dir NAME || exit 2` sets OUT to a new directory
# for its artifacts, under the one the caller names (P202_OUT_DIR) or else the
# instance's own (P202_EVAL_RUNTIME_DIR, install-instance.sh's). The pass
# leaves it in place for the caller to read.
p202_out_dir() {
    local root=${P202_OUT_DIR:-${P202_EVAL_RUNTIME_DIR:-}}
    if [ -z "$root" ]; then
        echo "Set P202_OUT_DIR to the directory this pass writes its artifacts under (or P202_EVAL_RUNTIME_DIR, the instance's own)." >&2
        return 1
    fi
    # shellcheck disable=SC2034 # OUT is the sourcing pass's
    mkdir -p "$root" && OUT=$(mktemp -d "$root/$1.XXXXXX")
}
