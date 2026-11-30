#!/usr/bin/env python3
"""ROLLUP-01: a change to a click is never left out of 202_dataengine with no queue row.

Run: python3 tests/proofs/rollup/dirty_hours_model.py        (CI does not run it)

An explicit-state explorer: every interleaving of the cron pass
(DataEngine::processDirtyHours()) with the writers of one 202_dirty_hours
key, for the bound printed. Two protocols are explored:

  old   read the unprocessed rows; per row: roll up; UPDATE processed=1,
        deleted=1 WHERE id; then DELETE WHERE deleted=1.
  new   read the rows that are unprocessed or taken; per row: UPDATE
        deleted=1 WHERE id (take); roll up; DELETE WHERE id AND deleted=1.

A writer is two steps: its change to the source commits, then it queues the
key (INSERT ... ON DUPLICATE KEY UPDATE processed=0, deleted=0). A writer
that queues inside the change's transaction is the schedule that runs the
two steps together, which is among those explored.

Checked in every state no actor can move from: the rollup holds the source's
latest version, or the key has a row the next pass reads.

Premises, not proved here: one pass at a time (Prosper202\\Cron\\CronLock; the
two-pass run below shows what holds without it), a writer queues no earlier
than its change is visible, and a rollup statement reads the source as it is
at one instant. The model is tied to the code by
tests/DataEngine/DirtyHourArmedDuringThePassIntegrationTest.php, which runs
the old protocol's shortest counterexample against the real pass, and by
DirtyHourWritersArmTheRowTest for the writers' statement.
"""
import sys

def explore(protocol, consumers, passes, writers):
    # state: (source, rolled, row, next_id, consumers, writers)
    # row: None or (id, processed, deleted)
    # consumer: (passes_left, pc, taken_id)  pc: 0 read, 1 take, 2 rollup, 3 finish, 4 delete, 5 idle
    # writer: 0 = change pending, 1 = queue pending, 2 = done
    init = (0, 0, None, 1, tuple((passes, 0, None) for _ in range(consumers)), tuple(0 for _ in range(writers)))
    seen = {init: None}
    stack = [init]
    bad = None
    while stack:
        st = stack.pop()
        source, rolled, row, next_id, cs, ws = st
        nxt = []
        for i, (left, pc, tid) in enumerate(cs):
            def with_c(c, source=source, rolled=rolled, row=row):
                return (source, rolled, row, next_id, cs[:i] + (c,) + cs[i + 1:], ws)
            if pc == 0:
                if left == 0:
                    continue
                if row is not None and (row[1] == 0 or (protocol == 'new' and row[2] == 1)):
                    first = 1 if protocol == 'new' else 2
                    nxt.append((f'c{i}:read', with_c((left, first, row[0]))))
                else:
                    nxt.append((f'c{i}:read-none', with_c((left, 4, None))))
            elif pc == 1:
                r = row
                if r is not None and r[0] == tid:
                    r = (r[0], r[1], 1)
                nxt.append((f'c{i}:take', with_c((left, 2, tid), row=r)))
            elif pc == 2:
                nxt.append((f'c{i}:rollup', with_c((left, 3, tid), rolled=source)))
            elif pc == 3:
                r = row
                if r is not None and r[0] == tid:
                    if protocol == 'old':
                        r = (r[0], 1, 1)
                    elif r[2] == 1:
                        r = None
                nxt.append((f'c{i}:finish', with_c((left, 4, None), row=r)))
            elif pc == 4:
                r = row
                if protocol == 'old' and r is not None and r[2] == 1:
                    r = None
                nxt.append((f'c{i}:delete', with_c((left - 1, 0, None), row=r)))
        for j, w in enumerate(ws):
            if w == 0:
                nxt.append((f'w{j}:change', (source + 1, rolled, row, next_id, cs, ws[:j] + (1,) + ws[j + 1:])))
            elif w == 1:
                if row is None:
                    nxt.append((f'w{j}:queue', (source, rolled, (next_id, 0, 0), next_id + 1, cs, ws[:j] + (2,) + ws[j + 1:])))
                else:
                    nxt.append((f'w{j}:queue', (source, rolled, (row[0], 0, 0), next_id, cs, ws[:j] + (2,) + ws[j + 1:])))
        if not nxt:
            if rolled != source and not (row is not None and (row[1] == 0 or (protocol == 'new' and row[2] == 1))):
                bad = st
                break
        for label, s2 in nxt:
            if s2 not in seen:
                seen[s2] = (st, label)
                stack.append(s2)
    trace = None
    if bad is not None:
        trace = []
        cur = bad
        while seen[cur] is not None:
            cur, label = seen[cur]
            trace.append(label)
        trace.reverse()
    return len(seen), trace

def main():
    ok = True
    for protocol, consumers, passes, writers, expect in [
        ('old', 1, 2, 2, False),
        ('new', 1, 4, 4, True),
        ('new', 2, 2, 3, True),
    ]:
        states, trace = explore(protocol, consumers, passes, writers)
        holds = trace is None
        print(f'{protocol}: {consumers} pass(es) at a time, {passes} passes each, {writers} writers: '
              f'{states} states, ' + ('holds' if holds else 'BROKEN by ' + ' '.join(trace)))
        ok = ok and holds == expect
    sys.exit(0 if ok else 1)

main()
