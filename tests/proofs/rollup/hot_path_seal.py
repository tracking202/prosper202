#!/usr/bin/env python3
"""ROLLUP-09: a redirect that rewrites a click without a mark leaves no clean summed hour stale.

Run: python3 tests/proofs/rollup/hot_path_seal.py            (CI does not run it)

The redirect (RollupDirty::rewriteNeedsMark()) skips the mark only for a
click younger than HOT_PATH_SECONDS, read on the clock after it took the
shared lock on its account's state row. A build (AttributionRollup) first
takes the same row's exclusive lock in a transaction of its own (fence()),
reads the clock F while holding it, commits, and only then begins the
transaction that reads and sums. It sums hours sealed at F and leaves dirty
every hour whose journeys or credits hold a click with click_time > F - SEAL.
Both constants are read from the PHP sources.

z3 over the integers, every time a free variable. t: the click's oldest row;
gx <= F <= rx: the fence's lock granted, the clock read, released; s >= rx:
the build's snapshot; gs <= now <= c: the redirect's shared lock granted, its
clock read, its commit (and release). The two locks never overlap: c <= gx
or gs >= rx. Nothing bounds c - now. Proved, for a redirect the snapshot does
not see (c > s) that skipped its mark:
  1. the click's own hour is not sealed at F, so no build with this fence
     sums it;
  2. a conversion hour holding the click is left dirty.
Also shown: a click exactly HOT_PATH_SECONDS old is marked, and without the
fence (the build reads its clock B with no lock, the redirect commits any
time later) claim 2 has a counterexample, the one the old code had.
Premises, stated and not proved: one clock for web servers and worker that
does not run back, and the unmarked click has no row older than t. Tied to
the code by tests/Attribution/HotPathRewriteAgainstABuildIntegrationTest.php
(both orders of the two locks, executed) and RollupPlanTest (the bound).
"""
import re
import sys
from pathlib import Path
import z3

root = Path(__file__).resolve().parents[3]
def const(path, name):
    m = re.search(r'const ' + name + r' = (\d+);', (root / path).read_text())
    if not m:
        sys.exit(f'{name} not found in {path}')
    return int(m.group(1))

HOT = const('202-config/Report/RollupDirty.php', 'HOT_PATH_SECONDS')
SEAL = const('202-config/Attribution/AttributionRollup.php', 'SEAL_SECONDS')
src = (root / '202-config/Report/RollupDirty.php').read_text()
if '(int) $firstClickTime <= ($now ?? time()) - self::HOT_PATH_SECONDS' not in src:
    sys.exit('hotPathRewriteNeedsMark() is not the rule this model states')
print(f'HOT_PATH_SECONDS={HOT} SEAL_SECONDS={SEAL}')

t, gx, F, rx, s, gs, now, c = z3.Ints('t gx F rx s gs now c')
unmarked = z3.Not(t <= now - HOT)                   # rewriteNeedsMark() answered false
base = [t >= 0, gx <= F, F <= rx, rx <= s, gs <= now, now <= c,
        z3.Or(c <= gx, gs >= rx),                    # S and X never held together
        c > s,                                       # the snapshot does not see the rewrite
        unmarked]
h = t / 3600
sealed_at_F = (h + 1) * 3600 <= F - SEAL
young = t > F - SEAL

def check(name, premises, claim, expect):
    so = z3.Solver()
    so.add(*premises, z3.Not(claim))
    got = so.check() == z3.unsat
    print(f'{name}: ' + ('proved' if got else f'counterexample {so.model()}'))
    return got == expect

ok = check('1. own hour not sealed at the fence', base, z3.Not(sealed_at_F), True)
ok &= check('2. conversion hour left dirty', base, young, True)
ok &= check('exactly HOT_PATH_SECONDS old is marked', [now - t == HOT], z3.Not(unmarked), True)
B = z3.Int('B')
old = [t >= 0, B <= c, now <= c, unmarked]          # no fence: B is any clock read before the commit
ok &= check('without the fence, 2 fails (expected)', old, t > B - SEAL, False)
sys.exit(0 if ok else 1)
