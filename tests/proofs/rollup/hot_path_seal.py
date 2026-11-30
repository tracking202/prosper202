#!/usr/bin/env python3
"""ROLLUP-09: a redirect that rewrites a click without a mark can leave no clean summed hour stale.

Run: python3 tests/proofs/rollup/hot_path_seal.py            (CI does not run it)

RollupDirty::hotPathRewriteNeedsMark() lets a redirect skip the mark when
the click's oldest row is at most HOT_PATH_SECONDS old. AttributionRollup
sums an hour only once it ended SEAL_SECONDS ago, and leaves an hour dirty
while a journey or credit in it names a click younger than SEAL_SECONDS.
Both constants are read from the PHP sources, so the proof is about the
numbers the code holds.

z3 over the integers, every time a free variable. t: the click's oldest
row; now: when the redirect decided; commit: when its transaction
committed; B: when a build summed. Proved, for every build that read its
data before the commit (a later build reads the rewritten click):
  1. the click's own hour is not summed at B;
  2. a conversion hour holding the click is left dirty at B.
Premises, stated and not proved: the transaction commits less than
SEAL_SECONDS - HOT_PATH_SECONDS after the decision, the web servers and the
worker read one clock, and the unmarked click has no row older than t. With
a commit exactly that long after, claim 2 fails by one second, which the
script shows.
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
print(f'HOT_PATH_SECONDS={HOT} SEAL_SECONDS={SEAL}')

t, now, commit, B = z3.Ints('t now commit B')
h = t / 3600
unmarked = z3.Not(t < now - HOT)                      # hotPathRewriteNeedsMark() is false
base = [t >= 0, now >= t, commit >= now, B <= commit, B >= 0, unmarked]
summed = (h + 1) * 3600 <= B - SEAL                   # the hour ended SEAL_SECONDS before B: advance() builds it
young = t > B - SEAL                                  # buildHours() leaves the hour dirty

def check(name, premise, claim, expect):
    s = z3.Solver()
    s.add(*base, premise, z3.Not(claim))
    res = s.check()
    got = res == z3.unsat
    print(f'{name}: ' + ('proved' if got else f'counterexample {s.model()}'))
    return got == expect

ok = check('1. own hour not summed', commit - now < SEAL - HOT, z3.Not(summed), True)
ok &= check('2. conversion hour left dirty', commit - now < SEAL - HOT, young, True)
ok &= check('2 at the boundary (commit exactly SEAL - HOT later) fails, as expected', commit - now <= SEAL - HOT, young, False)
sys.exit(0 if ok else 1)
