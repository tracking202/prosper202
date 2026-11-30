#!/usr/bin/env python3
"""ROLLUP-06: CreditCalculator::mulDivFloor() is floor(a*b/1e8), or floor((a*b + 5e7)/1e8)
rounding half up, with no intermediate above PHP_INT_MAX, for 0 <= a < 1e11
(a decimal(11,5) amount in 1e-5 units) and 0 <= b <= 1e8 (credit units).

Run: python3 tests/proofs/rollup/muldiv_floor.py             (CI does not run it)

z3 over the integers. The two products the code forms (hi*b and lo*b) are
free variables P and L bounded by their operands' bounds, so the proof is
linear: for every P and L the code's expression equals the exact quotient of
P*1e4 + L, and that is a*b because a = hi*1e4 + lo. The bounds on P and L are
the premise 0 <= hi < 1e7, 0 <= lo < 1e4, 0 <= b <= 1e8 multiplied out.

Tied to the code by CreditCalculatorPropertyTest::
testMulDivFloorAgreesWithASecondDecomposition, which runs the real function
against a reference that splits b instead of a.
"""
import sys
import z3

D = 100_000_000
INT_MAX = 2**63 - 1

P, L = z3.Ints('P L')            # hi*b, lo*b
half = z3.Int('half')            # 0, or d/2 when rounding half up
bounds = z3.And(P >= 0, P <= (10**7 - 1) * 10**8, L >= 0, L <= 9999 * 10**8, z3.Or(half == 0, half == D // 2))

q = P / 10_000                   # z3 integer division floors for a positive divisor
r = P % 10_000
inner = r * 10_000 + L + half
code = q + inner / D
exact = (P * 10_000 + L + half) / D

def prove(name, claim):
    s = z3.Solver()
    s.add(bounds, z3.Not(claim))
    res = s.check()
    print(f'{name}: ' + ('proved' if res == z3.unsat else f'NOT proved ({res}) {s.model() if res == z3.sat else ""}'))
    return res == z3.unsat

ok = prove('the code\'s quotient is the exact quotient', code == exact)
ok &= prove('no intermediate exceeds PHP_INT_MAX', z3.And(P <= INT_MAX, r * 10_000 <= INT_MAX, inner <= INT_MAX, code <= INT_MAX))
# The sanity of the encoding: a wrong formula must be refuted.
s = z3.Solver()
s.add(bounds, q + (r * 10_000 + L) / D != (P * 10_000 + L + half) / D)
planted = s.check() == z3.sat
print('a formula that drops the half is refuted: ' + ('yes' if planted else 'NO'))
sys.exit(0 if ok and planted else 1)
