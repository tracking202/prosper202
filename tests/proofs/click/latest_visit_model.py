#!/usr/bin/env python3
"""One latest visit per click: every order of the writers, to a bound.

Run:  python3 tests/proofs/click/latest_visit_model.py
CI does not run this. It needs nothing but Python 3.

Model of one click (clicks do not share rows or records):
  rows    the multiset of click_time values of its 202_clicks rows
  record  its 202_click_latest_visits.click_time, or None

Operations, as the code performs them under the click's lock:
  click(t)    MysqlClickRepository::recordClick(): the first row; no record.
              Enabled only while the click has no row.
  reclick(t)  recordReClick(): writeVisitRows() adds a row at t unless the
              click has one there (it rewrites that one), then
              LatestVisit::refresh(): record = GREATEST(record, MAX(rows)).
  old(t)      a re-click written by code from before the 1.9.79 upgrade made
              the table: always a new row, no record. Enabled only while the
              click has no record (that code does not run after the table
              exists; recordLatestVisit() logs instead of recording).
  repair()    repairVisits() / ReClickBackfill: LatestVisit::refresh().
  delete()    ClickRetention::deleteClicks(): every row and the record.

t ranges over TIMES in any order, so a clock that goes back is covered.

Proved for every sequence of up to DEPTH operations:
  I1  the record, when there is one, is MAX(rows);
  I2  with a record, the rows LatestVisit::isLatest() keeps (no record time
      later than the row's) are exactly the rows at MAX(rows), and never none;
  I3  once no old() row shares the click's greatest second, that is one row;
  I4  a record never outlives its rows.
and it prints the states where two rows are latest, which are exactly the
ones the code documents: two pre-1.9.79 rows in the click's latest second.

This is a model, not the code. tests/Click/LatestVisitIsOneRowIntegrationTest.php
runs click/reclick/repair against the real SQL of LatestVisit::refresh(),
isLatest() and of() on generated sequences and asserts I1 to I3 there.
"""
import sys
from itertools import product

TIMES = (0, 1, 2)
DEPTH = 7


def steps(state):
    rows, record = state
    if not rows:
        for t in TIMES:
            yield ("click", t), ((t,), None)
        return
    for t in TIMES:
        new = rows if t in rows else tuple(sorted(rows + (t,)))
        yield ("reclick", t), (new, max(new) if record is None else max(record, max(new)))
        if record is None:
            yield ("old", t), (tuple(sorted(rows + (t,))), None)
    yield ("repair",), (rows, max(rows) if record is None else max(record, max(rows)))
    yield ("delete",), ((), None)


def check(state, path):
    rows, record = state
    if not rows:
        assert record is None, ("I4", path, state)
        return 0
    if record is None:
        return 0
    assert record == max(rows), ("I1", path, state)
    latest = [t for t in rows if not record > t]
    assert latest and all(t == max(rows) for t in latest), ("I2", path, state)
    return len(latest)


seen = {((), None): ()}
frontier = [((), None)]
ties = set()
for _ in range(DEPTH):
    nxt = []
    for state in frontier:
        for op, after in steps(state):
            path = seen[state] + (op,)
            n = check(after, path)
            if n > 1:
                # I3: more than one latest row needs an old() row in the latest second.
                assert any(o[0] == "old" and o[1] == max(after[0]) for o in path), ("I3", path, after)
                ties.add(after)
            if after not in seen:
                seen[after] = path
                nxt.append(after)
    frontier = nxt

print(f"explored {len(seen)} states, every sequence of up to {DEPTH} operations over times {TIMES}")
print("I1, I2, I3, I4 hold in all of them")
print(f"{len(ties)} states have two latest rows, each from a pre-1.9.79 row in the latest second, e.g. {sorted(ties)[:3]}")
