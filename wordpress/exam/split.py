#!/usr/bin/env python3
"""Splits a store's exam files into a part for tuning and a sealed part, and opens the sealed part once.

    python3 split.py seal DIR --start 2027-03-01T08:00:00Z --tuning TUNING_DIR --sealed reserved.zip --seal reserved.sha256 [--end 2027-06-30T00:00:00Z] [--days 14]
    python3 split.py open reserved.zip --seal reserved.sha256 --to DIR

seal: orders of the final 14 days (--days: more, for a store with few orders) are reserved, and so is everybody who placed one. Their earlier orders go to
neither part, so no buyer is in both and the reserved part keeps its returning buyers. reserved.zip stays with
the store's owner. reserved.sha256 is committed to the repository before anything is tuned; it also holds the
hash of score.py, so the rules cannot change after the seal either, and of every script that made the files, so
that anyone can see they were the published ones. Orders placed before --start, the moment all three plugins were
on, and landings from before it are in neither part: the store's history is not the test, and does not make it longer.

open: refuses a changed file, a changed score.py, and a second opening. Standard library only.
"""
import argparse
import csv
import hashlib
import io
import os
import re
import sys
import zipfile
from datetime import datetime, timedelta, timezone

import score

RESERVED_DAYS = 14      # the fewest
TUNING_DAYS = 14        # the fewest
HERE = os.path.dirname(os.path.abspath(__file__))
SCRIPTS = ('score.py', 'landings.py', 'split.py', 'export-store.php', 'exam-recorder.php', 'ga4-answers.sql')
STAMP = '%Y-%m-%dT%H:%M:%SZ'


class SplitError(Exception):
    pass


def sha256(path):
    digest = hashlib.sha256()
    with open(path, 'rb') as handle:
        for block in iter(lambda: handle.read(1 << 20), b''):
            digest.update(block)
    return digest.hexdigest()


def as_csv(kind, rows):
    header = score.HEADERS[kind].split(',')
    out = io.StringIO()
    writer = csv.writer(out, lineterminator='\n')
    writer.writerow(header)
    writer.writerows([row[c] for c in header] for row in rows)
    return out.getvalue().encode('utf-8')


def divide(data, start, end=None, days=RESERVED_DAYS):
    """{'tuning': {file: bytes}, 'reserved': {file: bytes}} and what was done, in numbers."""
    times = [o.at for o in data.orders.values() if o.at >= start]
    if not times:
        raise SplitError('there are no orders since the start')
    end = end or max(times)
    if days < RESERVED_DAYS:
        raise SplitError('at least %d days are reserved' % RESERVED_DAYS)
    border = end - timedelta(days=days)
    if end - start < timedelta(days=days + TUNING_DAYS):
        raise SplitError('the test lasted %.1f days; it needs at least %d' % ((end - start).total_seconds() / 86400, days + TUNING_DAYS))
    if max(times) > end:
        raise SplitError('there are orders after the end given; export again or move the end')
    late = {o['buyer'] for o in data.orders.values() if o.at >= border}
    part = {i: 'reserved' if o.at >= border else 'dropped' if o['buyer'] in late or o.at < start else 'tuning' for i, o in data.orders.items()}
    files = {'tuning': {}, 'reserved': {}}

    def put(name, kind, rows, where):
        for side in files:
            files[side][name + '.csv'] = as_csv(kind, [row for row in rows if where(row) in (side, 'both')])

    put('orders', 'orders', data.orders.values(), lambda o: part[o['order_id']])

    def of_order(row):
        # A row for an order the store does not have is an error the final score must still see.
        return part.get(row['order_id'], 'reserved')

    used, tagged = {'tuning': set(), 'reserved': set()}, set()
    for plugin, answers in data.answers.items():
        rows = [row for found in answers.values() for row in found]
        put('answers_' + plugin, 'answers', rows, of_order)
        for row in rows:
            used.get(of_order(row), set()).add(row['click_id'])
            if of_order(row) == 'reserved' and row['campaign']:
                tagged.add(score.tags(row))
    for plugin, table in data.money.items():
        put('money_' + plugin, 'money', table.values(), of_order)

    def of_landing(row):
        if row.at < start:
            return 'dropped'  # No plugin was there to see it.
        if row['buyer'] in late or (not row['buyer'] and row.at >= border):
            return 'reserved'
        # An ad click that a reserved order's answer names must be in the final score's files, whoever came from it.
        named = (row['click_id'] and row['click_id'] in used['reserved']) or (not row['buyer'] and score.tags(row) in tagged)
        return 'both' if named else 'tuning'

    put('landings', 'landings', data.landings, of_landing)
    for row, side in [(row, of_landing(row)) for row in data.landings]:
        for one in used:
            if side in (one, 'both'):
                used[one].add(row['click_id'])

    def of_click(row):
        if row['gclid'] in used['reserved']:
            return 'both' if row['gclid'] in used['tuning'] else 'reserved'
        return 'tuning'

    put('clicks', 'clicks', data.clicks.values(), of_click)
    for name, rows in (('timings', data.timings), ('hosts', data.hosts)):
        if rows:
            put(name, name, rows, lambda row: 'both')
    counts = {k: sum(1 for v in part.values() if v == k) for k in ('tuning', 'reserved', 'dropped')}
    return files, dict(counts, border=border, end=end)


def no_personal_details(files):
    for side in files.values():
        for name, content in side.items():
            for number, line in enumerate(content.decode('utf-8').split('\n'), 1):
                if re.search(r'[^\s,"/]@[^\s,"/]+\.[a-z]', line, re.IGNORECASE):
                    raise SplitError('%s, row %d of its part, holds what looks like an email address; remove it from the export' % (name, number))


def seal(options):
    for path in (options.sealed, options.seal):
        if os.path.exists(path):
            raise SplitError('%s exists already; a seal is made once' % path)
    data = score.Data(options.directory)
    end = datetime.strptime(options.end, STAMP).replace(tzinfo=timezone.utc) if options.end else None
    files, done = divide(data, datetime.strptime(options.start, STAMP).replace(tzinfo=timezone.utc), end, options.days)
    no_personal_details(files)
    os.makedirs(options.tuning, exist_ok=True)
    if os.listdir(options.tuning):
        raise SplitError('%s is not empty' % options.tuning)
    for name, content in files['tuning'].items():
        with open(os.path.join(options.tuning, name), 'wb') as handle:
            handle.write(content)
    with zipfile.ZipFile(options.sealed, 'x', zipfile.ZIP_DEFLATED) as box:
        for name, content in sorted(files['reserved'].items()):
            box.writestr(zipfile.ZipInfo(name), content, zipfile.ZIP_DEFLATED)
    with open(options.seal, 'x', encoding='utf-8') as handle:
        handle.write('# Sealed %s. The test began %s. Orders from %s to %s: %d reserved, %d for tuning, %d left out (placed before the test, or a reserved buyer\'s earlier order).\n' % (
            datetime.now(timezone.utc).strftime(STAMP), options.start, done['border'].strftime(STAMP), done['end'].strftime(STAMP), done['reserved'], done['tuning'], done['dropped']))
        handle.write('%s  %s\n' % (sha256(options.sealed), os.path.basename(options.sealed)))
        for name in SCRIPTS:
            handle.write('%s  %s\n' % (sha256(os.path.join(HERE, name)), name))
    print('%d orders sealed in %s, %d for tuning in %s, %d left out. Commit %s now, and keep %s off the tuners\' machines.' % (
        done['reserved'], options.sealed, done['tuning'], options.tuning, done['dropped'], options.seal, options.sealed))


def open_once(options):
    with open(options.seal, encoding='utf-8') as handle:
        hashes = dict(reversed(line.split(None, 1)) for line in handle.read().splitlines() if line and not line.startswith('#'))
    for name, path in ((os.path.basename(options.sealed), options.sealed), ('score.py', os.path.join(HERE, 'score.py'))):
        if name not in hashes:
            raise SplitError('%s does not name %s' % (options.seal, name))
        if sha256(path) != hashes[name]:
            raise SplitError('%s is not the file that was sealed' % path)
    opened = re.sub(r'\.sha256$', '', options.seal) + '.opened'
    os.makedirs(options.to, exist_ok=True)
    if os.listdir(options.to):
        raise SplitError('%s is not empty' % options.to)
    try:
        with open(opened, 'x', encoding='utf-8') as handle:
            handle.write('Opened %s\n' % datetime.now(timezone.utc).strftime(STAMP))
    except FileExistsError:
        raise SplitError('%s says it was opened before; a second look is not a test' % opened)
    with zipfile.ZipFile(options.sealed) as box:
        for name in box.namelist():
            with open(os.path.join(options.to, os.path.basename(name)), 'wb') as handle:
                handle.write(box.read(name))
    print('Opened into %s. Commit %s. Now: python3 score.py %s' % (options.to, opened, options.to))


def main(argv=None):
    parser = argparse.ArgumentParser(description='Splits, seals and once opens the exam files.')
    commands = parser.add_subparsers(dest='command', required=True)
    one = commands.add_parser('seal')
    one.add_argument('directory')
    one.add_argument('--tuning', required=True)
    one.add_argument('--sealed', required=True)
    one.add_argument('--seal', required=True)
    one.add_argument('--start', required=True, help='the moment all three plugins were on, UTC')
    one.add_argument('--end', help='the end of the test, UTC; the last order when left out')
    one.add_argument('--days', type=int, default=RESERVED_DAYS, help='how many of the last days to reserve; decide it from the number of orders alone')
    two = commands.add_parser('open')
    two.add_argument('sealed')
    two.add_argument('--seal', required=True)
    two.add_argument('--to', required=True)
    options = parser.parse_args(argv)
    try:
        seal(options) if options.command == 'seal' else open_once(options)
    except (SplitError, score.InputError, OSError, ValueError, zipfile.BadZipFile) as error:
        print('split.py: %s' % error, file=sys.stderr)
        return 2
    return 0


if __name__ == '__main__':
    sys.exit(main())
