#!/usr/bin/env python3
"""
AUTH-07: no remember-me key outlives a change that ends the user's sign-ins.

Run:  python3 tests/proofs/auth/remember_me_race.py     (exit 0 when every claim holds)
CI does not run this script.

An explicit-state explorer: every interleaving of one password sign-in with
one change that ends the user's sign-ins (a new password, a switch-off, a
removal), under InnoDB's locks as the two use them.

The sign-in (202-login.php):
  read     AUTH::authenticate() reads the user's row, a plain read: the
           committed session generation g
  insert   AUTH::remember_me_on_auth() stores its key, autocommitted; it
           waits on a gap lock the change's delete holds (REPEATABLE READ)
  recheck  (the rule added in 1.9.81) a locking read of the generation; it
           waits while the change holds the user's row, and answers what was
           committed
  takeback (the same rule) the key is deleted when the generation read is not
           the one the session began at

The change (PasswordChange::store() and the other writers
RememberMeKeysRevokedTest lists), in one transaction:
  U  the user's row is written (its row lock is held until the commit)
  D  the user's keys are deleted (REPEATABLE READ: the gap is locked until
     the commit, so no key of the user is stored meanwhile)
  B  the generation is counted up (the row lock, if U did not take it)
  C  commit

The rule checked in every final state: no stored key belongs to a sign-in
that read a generation lower than the committed one.

Claims (asserted below):
  1. Without recheck/takeback the rule is broken, in either order of U and D.
  2. With them it holds in every interleaving, for both orders, under
     REPEATABLE READ, and no interleaving deadlocks.
  3. Under READ COMMITTED (no gap lock) it holds when U comes before D (every
     writer in the tree today) and is broken when D comes first.

The model is tied to the code by tests/Auth/SignInAcrossAChangeIntegrationTest.php,
which runs the real sign-in against a real server in five of these orders,
both sides of the delete included. The model's lock rules are InnoDB's as
documented, not executed here beyond those five.
"""

import sys

SIGN_IN = {"old": ["read", "insert"], "fixed": ["read", "insert", "recheck", "takeback"]}


def explore(code, order, isolation):
    """Returns (violations, deadlocks, finals), each a list of schedules."""
    s_steps = SIGN_IN[code]
    t_steps = list(order) + ["C"]
    violations, deadlocks, finals = [], [], []
    # state: s_pc, t_pc, G, pending_G, xlock, gaplock, key, sgen, reread
    # key: None | ("stored", gen) | ("deleted-uncommitted", gen)
    start = (0, 0, 0, 0, False, False, None, None, None)
    stack = [(start, [])]
    while stack:
        (s_pc, t_pc, G, pG, xlock, gaplock, key, sgen, reread), trace = stack.pop()
        moves = []
        if s_pc < len(s_steps):
            step = s_steps[s_pc]
            if step == "read":
                moves.append(("S.read", (s_pc + 1, t_pc, G, pG, xlock, gaplock, key, G, reread)))
            elif step == "insert" and not gaplock:
                moves.append(("S.insert", (s_pc + 1, t_pc, G, pG, xlock, gaplock, ("stored", sgen), sgen, reread)))
            elif step == "recheck" and not xlock:
                moves.append(("S.recheck", (s_pc + 1, t_pc, G, pG, xlock, gaplock, key, sgen, G)))
            elif step == "takeback":
                if reread == sgen:
                    moves.append(("S.keep", (s_pc + 1, t_pc, G, pG, xlock, gaplock, key, sgen, reread)))
                elif key is None or key[0] == "stored":
                    # a key the open change has deleted is locked until its commit
                    moves.append(("S.takeback", (s_pc + 1, t_pc, G, pG, xlock, gaplock, None, sgen, reread)))
        if t_pc < len(t_steps):
            step = t_steps[t_pc]
            if step == "U":
                moves.append(("T.U", (s_pc, t_pc + 1, G, pG, True, gaplock, key, sgen, reread)))
            elif step == "D":
                k = ("deleted-uncommitted", key[1]) if key is not None else None
                moves.append(("T.D", (s_pc, t_pc + 1, G, pG, xlock, isolation == "RR", k, sgen, reread)))
            elif step == "B":
                moves.append(("T.B", (s_pc, t_pc + 1, G, G + 1, True, gaplock, key, sgen, reread)))
            elif step == "C":
                k = None if key is not None and key[0] == "deleted-uncommitted" else key
                moves.append(("T.C", (s_pc, t_pc + 1, pG, pG, False, False, k, sgen, reread)))
        done = s_pc == len(s_steps) and t_pc == len(t_steps)
        if done:
            finals.append(trace)
            if key is not None and key[1] < G:
                violations.append(trace)
            continue
        if not moves:
            deadlocks.append(trace)
            continue
        for name, nxt in moves:
            stack.append((nxt, trace + [name]))
    return violations, deadlocks, finals


def main():
    ok = True
    for code in ("old", "fixed"):
        for order in ("UDB", "DUB"):
            for isolation in ("RR", "RC"):
                violations, deadlocks, finals = explore(code, order, isolation)
                expected_broken = code == "old" or (isolation == "RC" and order == "DUB")
                holds = not violations
                line = f"{code:5} order={order} {isolation}: {len(finals)} interleavings, " \
                       f"{len(violations)} break the rule, {len(deadlocks)} deadlock"
                if violations:
                    line += "; e.g. " + " ".join(violations[0])
                print(line)
                if holds == expected_broken or deadlocks:
                    ok = False
                    print("  UNEXPECTED")
    print("every claim holds" if ok else "A CLAIM FAILED")
    return 0 if ok else 1


if __name__ == "__main__":
    sys.exit(main())
