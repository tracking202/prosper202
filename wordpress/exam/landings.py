#!/usr/bin/env python3
"""Makes landings.csv (FORMAT.md) from the store's own access log. Standard library only.

    python3 landings.py --orders private-orders.csv --host shop.example [--host www.shop.example]
                        --out landings.csv ACCESS_LOG [ACCESS_LOG ...]

The log is Apache's or nginx's "combined" format, plain or .gz, in any order. A log line may end with one
more quoted field, a visitor number the web server itself hands out (Apache mod_usertrack, nginx userid); it is
used when it is there, and is what finds a buyer again after a change of network. private-orders.csv comes from
export-store.php and holds addresses: it stays on the store owner's machine and is deleted afterwards. landings.csv
holds none.

How a landing is tied to a buyer, without asking any plugin:
  1. A visitor is the web server's visitor number, or else the address and the browser's name together. Of an
     IPv6 address the first half counts, since the rest changes every day on the same line. A number handed
     out only after the banner's "yes" comes later than the landing, so it is given to what the same address and
     browser asked for in the half hour before, unless two numbers began there in that time. A number seen with
     more than two browsers' names on one day came out of a cache and is not used.
  2. An order's visitor is the one that opened its "order received" page, or else the one whose address and
     browser the order itself was placed with.
  3. Each visitor tied to exactly one buyer hands that buyer all of its ad landings.
  4. A visitor tied to two buyers (one office, one shared computer) proves nothing: its landings are given to
     each of them as unknown, so those orders are neither won nor lost by anybody.
"""
import argparse
import csv
import gzip
import ipaddress
import re
import sys
from collections import defaultdict
from datetime import datetime, timedelta, timezone
from urllib.parse import parse_qsl, urlsplit

LINE = re.compile(r'^(\S+) \S+ .*?\[(\d\d/\w{3}/\d{4}:\d\d:\d\d:\d\d [+-]\d{4})\] "((?:[^"\\]|\\.)*)" (\d{3}) (?:\d+|-)'
                  r'(?: "((?:[^"\\]|\\.)*)" "((?:[^"\\]|\\.)*)")?(?: "((?:[^"\\]|\\.)*)")?\s*$')
HEADER = ['landing_id', 'landed_at', 'buyer', 'is_ad', 'platform', 'click_id_type', 'click_id', 'campaign_id', 'ad_group_id', 'ad_id',
          'source', 'medium', 'campaign', 'content', 'term']
PRIVATE = ['order_id', 'buyer', 'placed_at', 'ip', 'user_agent']
# A click id, its platform, and whether the platform only ever puts it on paid clicks. In the order of trust:
# Google sends gclid and gbraid together, and gclid is the one its click record knows.
CLICK_IDS = (('gclid', 'google', True), ('wbraid', 'google', True), ('gbraid', 'google', True), ('dclid', 'google', True),
             ('msclkid', 'microsoft', True), ('ttclid', 'tiktok', True), ('twclid', 'x', True), ('li_fat_id', 'linkedin', True),
             ('sccid', 'snapchat', True), ('rdt_cid', 'reddit', True), ('oppref', 'other', True), ('tblci', 'other', True),
             ('dicbo', 'other', True), ('aleid', 'other', True), ('yclid', 'other', True), ('vmcid', 'other', True),
             ('fbclid', 'meta', False), ('epik', 'pinterest', False))
TYPES = ('gclid', 'wbraid', 'gbraid', 'dclid', 'msclkid', 'ttclid', 'twclid', 'li_fat_id', 'sccid', 'rdt_cid', 'fbclid', 'epik')
# An ad's own numbers, filled in by its tracking template. Digits under one of these names come from no other place.
NUMBERS = (('campaign_id', ('gad_campaignid', 'utm_id', 'campaignid', 'campaign_id', 'hsa_cam')),
           ('ad_group_id', ('adgroupid', 'ad_group_id', 'adset_id', 'hsa_grp')), ('ad_id', ('creative', 'ad_id', 'adid', 'hsa_ad')))
PAID = re.compile(r'(^|[^a-z])(cpc|ppc|cpm|cpv|cpa|cpp|cpl|cpe|cpi|paid[a-z]*|ad|ads|banner|sponsored|retargeting|remarketing|display|pmax|sem)([^a-z]|$)')
SOURCES = (('google', 'google'), ('adwords', 'google'), ('youtube', 'google'), ('bing', 'microsoft'), ('microsoft', 'microsoft'),
           ('facebook', 'meta'), ('instagram', 'meta'), ('meta', 'meta'), ('fb', 'meta'), ('ig', 'meta'), ('tiktok', 'tiktok'),
           ('pinterest', 'pinterest'), ('twitter', 'x'), ('x', 'x'), ('linkedin', 'linkedin'), ('snapchat', 'snapchat'), ('reddit', 'reddit'))


# A placeholder the ad platform did not fill in: {creative}, {{ad.name}}, __CID__.
UNFILLED = re.compile(r'\{+[^{}]*\}+|__[A-Z0-9_]+__')
BEFORE_THE_NUMBER = timedelta(minutes=30)
NAMES_A_DAY = 2


class LogError(Exception):
    pass


def platform_of(source):
    words = re.split(r'[^a-z0-9]+', source.lower())
    return next((platform for word, platform in SOURCES if word in words), 'other')


def clean(value):
    """One line of text, as it arrived otherwise."""
    return re.sub(r'[\x00-\x1f\x7f]+', ' ', value).strip()


def landing(target):
    """The ad named by a requested address, or None when it names none."""
    values = {}
    for name, value in parse_qsl(urlsplit(target).query, encoding='utf-8', errors='replace'):
        # The last of a repeated name that was filled in: an ad platform adds its own after whatever the link already
        # had, and WordPress's $_GET keeps the last too. ga4-answers.sql does the same; test_landings.py compares them.
        value = clean(value)
        if value and not UNFILLED.fullmatch(value):
            values[name.lower()] = value
    row = dict.fromkeys(HEADER, '')
    for column, name in (('source', 'utm_source'), ('medium', 'utm_medium'), ('campaign', 'utm_campaign'), ('content', 'utm_content'), ('term', 'utm_term')):
        row[column] = values.get(name, '')
    for column, names in NUMBERS:
        row[column] = next((values[n] for n in names if re.fullmatch(r'[0-9]{1,30}', values.get(n, ''))), '')
    # Pinterest says so itself: pp=0 is a paid click, pp=1 an unpaid one on a saved copy of the ad.
    paid = bool(PAID.search(row['medium'].lower()) or row['ad_id'] or row['ad_group_id'] or values.get('pp') == '0')
    row['is_ad'] = 'yes'
    for name, platform, always_paid in CLICK_IDS:
        if name in values:
            return dict(row, platform=platform, click_id_type=name if name in TYPES else 'other', click_id=values[name], is_ad='yes' if always_paid or paid else 'unknown')
    # Private windows take the gclid away and leave these, which Google puts on every ad's address and nowhere else.
    if 'gad_campaignid' in values or 'gad_source' in values:
        row['source'] = row['source'] or 'google'
        return dict(row, platform='google', is_ad='yes' if row['campaign_id'] else 'unknown')
    if paid and (row['source'] or row['campaign_id'] or row['ad_id']):
        return dict(row, platform=platform_of(row['source'] or values.get('hsa_net', '')))
    return None


def network(ip):
    try:
        address = ipaddress.ip_address(ip)
    except ValueError:
        return ip
    if address.version == 4:
        return ip
    return str(address.ipv4_mapped or ipaddress.ip_network((int(address) >> 64 << 64, 64)))


def read_log(path, hosts):
    opener = gzip.open if path.endswith('.gz') else open
    with opener(path, 'rt', encoding='utf-8', errors='backslashreplace', newline='\n') as handle:
        for number, line in enumerate(handle, 1):
            found = LINE.match(line)
            if not found:
                raise LogError('%s line %d is not in the combined log format: %.120r' % (path, number, line))
            ip, when, request, status, referrer, agent, visitor = found.groups()
            parts = request.split(' ')
            if len(parts) != 3 or not parts[1].startswith('/'):
                continue  # Not a page: a broken request the server answered 400, or a proxy probe.
            at = datetime.strptime(when, '%d/%b/%Y:%H:%M:%S %z').astimezone(timezone.utc)
            agent = (agent or '').replace('\\"', '"').replace('\\\\', '\\')
            yield dict(at=at, method=parts[0], target=parts[1], status=int(status), agent=agent,
                       inside=(urlsplit(referrer or '').hostname or '') in hosts,
                       # nginx writes "-examid=7F" when it hands the number out and "examid=7F-" when it gets it back.
                       number=(visitor or '').strip('-'), address=('address', network(ip), agent))


def read_orders(path):
    with open(path, encoding='utf-8', newline='') as handle:
        reader = csv.DictReader(handle, strict=True)
        if reader.fieldnames != PRIVATE:
            raise LogError('%s: the header must be exactly %s' % (path, ','.join(PRIVATE)))
        orders = {}
        for row in reader:
            if None in row or None in row.values() or not re.fullmatch(r'[0-9a-f]{64}', row['buyer']):
                raise LogError('%s line %d cannot be read' % (path, reader.line_num))
            orders[row['order_id']] = row
        return orders


def number_visitors(requests):
    """Puts on each request who made it: [number, address and browser], or the second alone."""
    names = defaultdict(set)
    for r in requests:
        names[r['number'], r['at'].date()].add(r['address'][2])
    cached = {number for (number, _), browsers in names.items() if len(browsers) > NAMES_A_DAY} | {''}
    begun, seen = defaultdict(list), set(cached)
    for r in requests:
        if r['number'] not in seen:
            seen.add(r['number'])
            begun[r['address']].append((r['at'], r['number']))
    for r in requests:
        number = '' if r['number'] in cached else r['number']
        if not r['number']:
            soon = [n for at, n in begun.get(r['address'], ()) if r['at'] <= at <= r['at'] + BEFORE_THE_NUMBER]
            number = soon[0] if len(soon) == 1 else ''
        r['visitors'] = [('number', number)] * bool(number) + [r['address']]
    return len(cached) - 1


def build(orders, requests, since=None):
    """The rows; of how many orders the log shows the buyer, and of how many it could; how many numbers came out of a cache."""
    requests = sorted(requests, key=lambda r: r['at'])
    cached = number_visitors(requests)
    buyers = defaultdict(set)
    seen = {visitor for r in requests for visitor in r['visitors']}
    found, numbered = {}, set()
    for r in requests:
        received = re.search(r'/order-received/(\d+)/', urlsplit(r['target']).path)
        order = orders.get(received.group(1)) if received else None
        # Only the first opening, soon after the order: the link may be opened by others later.
        if order and order['order_id'] not in found:
            placed = datetime.strptime(order['placed_at'], '%Y-%m-%dT%H:%M:%SZ').replace(tzinfo=timezone.utc)
            if timedelta(minutes=-1) <= r['at'] - placed <= timedelta(hours=1):
                found[order['order_id']] = True
                buyers[r['visitors'][0]].add(order['buyer'])
                numbered.update([order['buyer']] if r['visitors'][0][0] == 'number' else [])
    for number, order in orders.items():
        visitor = ('address', network(order['ip']), order['user_agent'])
        if order['ip'] and visitor in seen:
            buyers[visitor].add(order['buyer'])
            found[number] = True
    rows = []
    for r in requests:
        if r['method'] != 'GET' or r['status'] >= 400 or r['inside'] or (since and r['at'] < since):
            continue
        row = landing(r['target'])
        if row is None:
            continue
        visitor = next((v for v in r['visitors'] if buyers.get(v)), None)
        who = buyers[visitor] if visitor else set()
        # Same address, but the server's own number says it may be another browser than the one that ordered.
        doubtful = len(who) > 1 or (visitor and visitor[0] == 'address' and r['visitors'][0][0] == 'number' and who <= numbered)
        for buyer in sorted(who) or ['']:
            one = dict(row, buyer=buyer, landed_at=r['at'].strftime('%Y-%m-%dT%H:%M:%SZ'), landing_id='L%d' % (len(rows) + 1))
            if doubtful:
                one['is_ad'] = 'unknown'
            rows.append(one)
    # Not every order can be in it: some were placed before the log began, or by the shop or a subscription.
    first = requests[0]['at'].strftime('%Y-%m-%dT%H:%M:%SZ') if requests else ''
    could = [number for number, o in orders.items() if o['ip'] and first and o['placed_at'] >= first]
    return rows, (len(found.keys() & set(could)), len(could)), cached


def main(argv=None):
    parser = argparse.ArgumentParser(description='Makes landings.csv from the access log.')
    parser.add_argument('logs', nargs='+')
    parser.add_argument('--orders', required=True)
    parser.add_argument('--host', action='append', required=True, help="the store's own host name; links inside the store are not landings")
    parser.add_argument('--since', default='', help='the moment all three plugins were on, e.g. 2027-03-01T08:00:00Z; earlier landings are left out')
    parser.add_argument('--out', required=True)
    options = parser.parse_args(argv)
    try:
        orders = read_orders(options.orders)
        since = datetime.strptime(options.since, '%Y-%m-%dT%H:%M:%SZ').replace(tzinfo=timezone.utc) if options.since else None
        rows, known, cached = build(orders, (r for path in options.logs for r in read_log(path, set(options.host))), since)
    except (LogError, OSError, csv.Error, ValueError) as error:
        print('landings.py: %s' % error, file=sys.stderr)
        return 2
    with open(options.out, 'w', encoding='utf-8', newline='') as handle:
        out = csv.DictWriter(handle, HEADER, lineterminator='\n')
        out.writeheader()
        out.writerows(rows)
    tied = [r for r in rows if r['buyer']]
    print('%d ad landings, %d tied to a buyer, %d of those not proven to be that buyer coming from an ad.' % (len(rows), len(tied), sum(1 for r in tied if r['is_ad'] == 'unknown')))
    print('The log shows the buyer of %d of the %d orders placed since it began.%s' % (known + ('' if known[0] * 2 >= known[1] else
          ' That is few: is it the log of whatever answers the visitor first, with whole addresses, for all the weeks?',)))
    if cached:
        print('%d visitor numbers went to several browsers and were not used: a cache keeps the number. Set it in the outermost layer.' % cached)
    return 0


if __name__ == '__main__':
    sys.exit(main())
