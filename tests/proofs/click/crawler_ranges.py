#!/usr/bin/env python3
"""CrawlerRanges::contains() as a set of 32-bit addresses.

Run:  python3 tests/proofs/click/crawler_ranges.py
CI does not run this. It needs z3 (pip install z3-solver).

Model: x is what ip2long() answers for an IPv4 address on a 64-bit PHP, an
integer 0 <= x < 2^32. `code(x)` is the fourteen comparisons of
202-config/Click/Filter/CrawlerRanges.php, in its order, transcribed by hand.

Proved, for every x in the domain:
  1. the fifth Google range (written as negative numbers) never holds x;
  2. code(x) is exactly "x is in one of the thirteen intervals" that
     tests/Click/Filter/CrawlerRangesInvariantTest.php lists;
  3. no x is in two of those intervals.

The model is tied to the code by that test, which asks the real function at
every interval boundary, its neighbours and its middle. Between two
neighbouring boundaries both sides are constant (each is a conjunction of
comparisons with constants), so agreement at the boundaries is agreement
everywhere; this script is the proof that the transcription itself says so.
"""
import sys
from z3 import And, Int, Not, Or, Solver, unsat

CODE = [
    (1208926208, 1208942591), (3512041472, 3512074239), (1123631104, 1123639295), (1089052672, 1089060863),
    (-782925824, -782893057),
    (1094189056, 1094451199), (3515031552, 3515039743), (3633393664, 3633397759), (3640418304, 3640426495),
    (1209925632, 1209991167), (1241907200, 1241972735), (637534208, 654311423), (3475898368, 3475963903),
    (1093926912, 1094189055),
]
INTERVALS = [
    (637534208, 654311423), (1089052672, 1089060863), (1093926912, 1094189055), (1094189056, 1094451199),
    (1123631104, 1123639295), (1208926208, 1208942591), (1209925632, 1209991167), (1241907200, 1241972735),
    (3475898368, 3475963903), (3512041472, 3512074239), (3515031552, 3515039743), (3633393664, 3633397759),
    (3640418304, 3640426495),
]

x = Int("x")
domain = And(x >= 0, x < 2**32)
code = Or([And(x >= lo, x <= hi) for lo, hi in CODE])
spec = Or([And(x >= lo, x <= hi) for lo, hi in INTERVALS])


def proved(name, claim):
    s = Solver()
    s.add(domain, Not(claim))
    if s.check() != unsat:
        print("COUNTEREXAMPLE", name, s.model())
        sys.exit(1)
    print("proved:", name)


proved("the negative range holds no address", Not(And(x >= -782925824, x <= -782893057)))
proved("the comparisons are the thirteen intervals", code == spec)
for i, (lo1, hi1) in enumerate(INTERVALS):
    for lo2, hi2 in INTERVALS[i + 1:]:
        proved(f"[{lo1},{hi1}] and [{lo2},{hi2}] are disjoint", Not(And(x >= lo1, x <= hi1, x >= lo2, x <= hi2)))
assert -782925824 + 2**32 == 3512041472 and -782893057 + 2**32 == 3512074239
print("the negative range is the second range, written as a signed 32-bit number")
