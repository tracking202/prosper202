#!/usr/bin/env python3
"""Scores the exam files described in FORMAT.md. Python 3.8 or later, standard library only.

    python3 score.py DIR [--json FILE] [--generated]

Exit status: 0 PASS, 1 FAIL, 3 NOT ENOUGH DATA, 2 when a file cannot be read.

THE RULES, fixed before any store's data was seen:

Scored orders       counted orders that are not renewals.
The order's moment  the last time its buyer pressed "Place order" for it, not the date WooCommerce first made
                    the record, which it keeps when it takes an unpaid order up again. Paying is not placing.
The true ad         the buyer's last ad landing in landings.csv at or before that moment and no more than
                    90 days before it. A Google click is then looked up in Google's own record by gclid.
Unknown             an order whose truth cannot be settled: the consent is unknown, the order's moment is not
                    known and an ad landing followed its first date, the last landing is not proven to be
                    this buyer coming from an ad, its gclid is not in Google's record, Google dates that
                    click outside the 90 days, or the order is in doubt. Unknown orders are counted and
                    shown, never won or lost.
In doubt            any plugin names, by its click id, an ad click that was recorded and tied to no buyer, and
                    that came after the ad the log gives this buyer (or the log gives none; then an ad named
                    by its tags alone counts too, for a plugin that keeps no click id). The log loses a buyer
                    who changes networks, so the plugin may be right and may not. Unknown for every plugin.
                    And since a plugin could hide a wrong answer this way, the verdict is reached twice, with
                    these orders left out and with the log's word taken for them: a part of it on which the
                    two disagree is NOT ENOUGH DATA.
Refused consent     no plugin may name an ad. Left out of every share; an ad named anyway is shown.
No answer           the banner was never answered. Where the store must ask first that is no consent, so these
                    are left out of every share as well; they are counted and shown apart from a refusal.
                    Consent is that of the browser the order was placed with. An ad named although that
                    browser gave none is shown with how many of those buyers had said yes with another order.
Judged orders       scored orders with a true ad. The main comparison uses those whose true ad is a Google
                    click in Google's record. Every other source is shown apart.
Right ad            one of the plugin's rows names the same click; or another Google click on the same ad;
                    or the same ad by its number, or by utm_campaign and utm_content. Where Google names
                    no ad (Performance Max) the campaign is enough. A row whose gclid belongs to a
                    different ad is wrong whatever else it says.
Right campaign      the same one level up. Shown beside the main figure, not part of the verdict.
Share               right orders / judged orders. No answer counts as not right.
Paired difference   Prosper202's share less the rival's, over the same judged orders.
95% range           Tango's score interval for a paired difference, with the counts divided by the design
                    effect of buyers who order more than once.
"""
import argparse
import csv
import json
import math
import os
import random
import re
import sys
from collections import Counter, defaultdict
from datetime import datetime, timedelta, timezone
from decimal import Decimal

Z95 = 1.959963984540054
Z80 = 0.8416212335729143
LOOKBACK_DAYS = 90
TARGET_SHARE = 0.95
MIN_JUDGED = 200        # Google orders needed before a share can pass
MIN_DAYS = 13           # days between the first and last scored order (the reserved part is 14 days)
MIN_REFUNDS = 5
MIN_RENEWALS = 5
SMALLEST_WIN = 0.05     # the smallest lead the test is sized to find
MIN_TIMINGS = 30
MAX_RIVAL_ROWS = 6

OURS = 'prosper202'
RIVALS = ('pixelyoursite', 'pixelmanager')
REFERENCE = 'woocommerce'
NAMES = {
    'prosper202': 'Prosper202', 'pixelyoursite': 'PixelYourSite', 'pixelmanager': 'Pixel Manager',
    'woocommerce': 'WooCommerce', 'none': 'no plugin', 'all': 'all three',
}
PLATFORMS = ('google', 'microsoft', 'meta', 'tiktok', 'pinterest', 'x', 'linkedin', 'snapchat', 'reddit', 'other')
CLICK_ID_PLATFORM = {
    'gclid': 'google', 'wbraid': 'google', 'gbraid': 'google', 'dclid': 'google', 'msclkid': 'microsoft',
    'fbclid': 'meta', 'ttclid': 'tiktok', 'epik': 'pinterest', 'twclid': 'x', 'li_fat_id': 'linkedin',
    'sccid': 'snapchat', 'rdt_cid': 'reddit', 'other': 'other',
}
NOT_COUNTED = ('pending', 'failed', 'cancelled', 'trash')
DRAFTS = ('checkout-draft', 'auto-draft', 'draft')

HEADERS = {
    'orders': 'order_id,buyer,created_at,placed_at,currency,decimals,gross,refunded,net,status,counted,is_renewal,original_order_id,consent',
    'landings': 'landing_id,landed_at,buyer,is_ad,platform,click_id_type,click_id,campaign_id,ad_group_id,ad_id,source,medium,campaign,content,term',
    'clicks': 'gclid,click_date,campaign_id,campaign_name,ad_group_id,ad_id',
    'answers': 'order_id,platform,click_id_type,click_id,campaign_id,ad_group_id,ad_id,source,medium,campaign,content,term,clicked_at,currency,net',
    'money': 'order_id,kind,original_order_id,currency,decimals,gross,refunded,net',
    'timings': 'sample_id,arm,step,ms',
    'hosts': 'host,php,database,wordpress,woocommerce,order_storage,plugin,result,note',
}


class InputError(Exception):
    pass


class Row(dict):
    """A CSV row that knows where it came from, so a bad value can be named."""

    def __init__(self, values, path, line):
        super().__init__(values)
        self.path = path
        self.line = line

    def bad(self, column, why):
        raise InputError('%s line %d, column %s: %s (value: %r)' % (self.path, self.line, column, why, self.get(column)))


def read_csv(path, kind):
    header = HEADERS[kind].split(',')
    name = os.path.basename(path)
    rows = []
    try:
        with open(path, encoding='utf-8', errors='strict', newline='') as handle:
            reader = csv.reader(handle, strict=True)
            try:
                first = next(reader)
            except StopIteration:
                raise InputError('%s line 1: the file is empty; its first line must be: %s' % (name, ','.join(header)))
            if first != header:
                raise InputError('%s line 1: the header is %r; it must be exactly: %s' % (name, ','.join(first), ','.join(header)))
            for values in reader:
                if len(values) != len(header):
                    raise InputError('%s line %d: %d columns; it must have %d' % (name, reader.line_num, len(values), len(header)))
                row = Row(zip(header, values), name, reader.line_num)
                for column, value in row.items():
                    if value != value.strip():
                        row.bad(column, 'it begins or ends with a space')
                    if any(ord(c) < 32 for c in value):
                        row.bad(column, 'it holds a control character')
                rows.append(row)
    except FileNotFoundError:
        raise InputError('%s: the file is missing' % name)
    except UnicodeDecodeError as error:
        raise InputError('%s: not UTF-8 at byte %d' % (name, error.start))
    except csv.Error as error:
        raise InputError('%s line %d: not a readable CSV line: %s' % (name, reader.line_num, error))
    return rows


def need(row, column):
    if row[column] == '':
        row.bad(column, 'it is blank')
    return row[column]


def one_of(row, column, allowed, blank=False):
    value = row[column]
    if value == '' and blank:
        return value
    if value not in allowed:
        row.bad(column, 'it must be one of: %s' % ', '.join(allowed))
    return value


def when(row, column, blank=False):
    value = row[column]
    if value == '' and blank:
        return None
    if not re.fullmatch(r'\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ', value, re.ASCII):
        row.bad(column, 'it must be a UTC time such as 2027-01-31T09:05:00Z')
    try:
        return datetime.strptime(value, '%Y-%m-%dT%H:%M:%SZ').replace(tzinfo=timezone.utc)
    except ValueError:
        row.bad(column, 'there is no such time')


def day(row, column):
    if not re.fullmatch(r'\d{4}-\d\d-\d\d', row[column], re.ASCII):
        row.bad(column, 'it must be a date such as 2027-01-31')
    try:
        return datetime.strptime(row[column], '%Y-%m-%d').date()
    except ValueError:
        row.bad(column, 'there is no such date')


def money(row, column, decimals):
    pattern = r'\d{1,15}' if decimals == 0 else r'\d{1,15}\.\d{%d}' % decimals
    if not re.fullmatch(pattern, row[column], re.ASCII):
        row.bad(column, 'it must be an amount with exactly %d digits after the point and no sign' % decimals)
    return Decimal(row[column])


def digits(row, column):
    if not re.fullmatch(r'[0-4]', row[column]):
        row.bad(column, 'it must be a digit from 0 to 4')
    return int(row[column])


def number_id(row, column):
    if row[column] != '' and not re.fullmatch(r'\d{1,30}', row[column], re.ASCII):
        row.bad(column, 'it must be digits, or blank')


def currency(row):
    if not re.fullmatch(r'[A-Z]{3}', row['currency']):
        row.bad('currency', 'it must be a three-letter currency code')


def buyer(row, blank=False):
    if row['buyer'] == '' and blank:
        return
    if not re.fullmatch(r'[0-9a-f]{64}', row['buyer']):
        row.bad('buyer', 'it must be 64 hex digits; a name or an email must never be here')


def click_pair(row):
    one_of(row, 'click_id_type', tuple(CLICK_ID_PLATFORM), blank=True)
    if (row['click_id_type'] == '') != (row['click_id'] == ''):
        row.bad('click_id', 'click_id_type and click_id go together: give both or neither')
    if row['click_id_type'] and row['platform'] != CLICK_ID_PLATFORM[row['click_id_type']]:
        row.bad('platform', 'a %s belongs to %s' % (row['click_id_type'], CLICK_ID_PLATFORM[row['click_id_type']]))


def original(row, renewal):
    if renewal != (row['original_order_id'] != ''):
        row.bad('original_order_id', 'a renewal names the order that began it, and no other order does')


def unique(rows, column):
    seen = {}
    for row in rows:
        value = need(row, column)
        if value in seen:
            row.bad(column, 'it is already on line %d' % seen[value].line)
        seen[value] = row
    return seen


def read_orders(path):
    rows = read_csv(path, 'orders')
    orders = unique(rows, 'order_id')
    for row in rows:
        buyer(row)
        row.at = when(row, 'created_at')
        row.moment_known = row['placed_at'] != ''
        if row.moment_known:
            placed = when(row, 'placed_at')
            if placed < row.at:
                row.bad('placed_at', 'an order cannot be placed before it was created')
            row.at = placed
        currency(row)
        decimals = digits(row, 'decimals')
        row.gross, row.refunded, row.net = (money(row, c, decimals) for c in ('gross', 'refunded', 'net'))
        need(row, 'status')
        if row['status'].startswith('wc-') or row['status'] in DRAFTS:
            row.bad('status', 'give the status without wc-, and leave drafts out')
        should = 'no' if row['status'] in NOT_COUNTED else 'yes'
        if one_of(row, 'counted', ('yes', 'no')) != should:
            row.bad('counted', 'an order that is %s must have counted %s' % (row['status'], should))
        row.counted = should == 'yes'
        if row.refunded > row.gross:
            row.bad('refunded', 'more was refunded than the order was worth')
        if row.net != (row.gross - row.refunded if row.counted else 0):
            row.bad('net', 'it must be gross less refunded, or zero when counted is no')
        row.renewal = one_of(row, 'is_renewal', ('yes', 'no')) == 'yes'
        original(row, row.renewal)
        one_of(row, 'consent', ('granted', 'refused', 'unanswered', 'not_asked', 'unknown'))
    for row in rows:
        if row.renewal and row['original_order_id'] in orders and orders[row['original_order_id']].renewal:
            row.bad('original_order_id', 'it names another renewal; it must name the order that began the subscription')
    return orders


def read_landings(path):
    rows = read_csv(path, 'landings')
    unique(rows, 'landing_id')
    for row in rows:
        row.at = when(row, 'landed_at')
        buyer(row, blank=True)
        one_of(row, 'is_ad', ('yes', 'unknown'))
        one_of(row, 'platform', PLATFORMS)
        click_pair(row)
        for column in ('campaign_id', 'ad_group_id', 'ad_id'):
            number_id(row, column)
        if not any(row[c] for c in ('click_id', 'campaign_id', 'ad_id', 'source', 'campaign')):
            row.bad('click_id', 'the landing names no click, campaign or source, so it is not an ad landing')
    return rows


def read_clicks(path):
    rows = read_csv(path, 'clicks')
    clicks = unique(rows, 'gclid')
    for row in rows:
        row.on = day(row, 'click_date')
        need(row, 'campaign_id')
        for column in ('campaign_id', 'ad_group_id', 'ad_id'):
            number_id(row, column)
    return clicks


AD_COLUMNS = ('click_id_type', 'click_id', 'campaign_id', 'ad_group_id', 'ad_id', 'source', 'medium', 'campaign', 'content', 'term')


def read_answers(path, most_rows):
    answers = defaultdict(list)
    for row in read_csv(path, 'answers'):
        need(row, 'order_id')
        if one_of(row, 'platform', PLATFORMS, blank=True):
            click_pair(row)
        else:
            for column in AD_COLUMNS:
                if row[column]:
                    row.bad(column, 'platform is blank, which means no ad, so this must be blank too')
        for column in ('campaign_id', 'ad_group_id', 'ad_id'):
            number_id(row, column)
        when(row, 'clicked_at', blank=True)
        if (row['currency'] == '') != (row['net'] == ''):
            row.bad('net', 'currency and net go together: give both or neither')
        if row['net']:
            currency(row)
            if not re.fullmatch(r'\d{1,15}(\.\d{1,4})?', row['net'], re.ASCII):
                row.bad('net', 'it must be a plain amount, not negative')
        answers[row['order_id']].append(row)
        if len(answers[row['order_id']]) > most_rows:
            row.bad('order_id', 'the order has more than %d row%s' % (most_rows, '' if most_rows == 1 else 's'))
    return dict(answers)


def read_money(path):
    rows = read_csv(path, 'money')
    table = unique(rows, 'order_id')
    for row in rows:
        original(row, one_of(row, 'kind', ('order', 'renewal')) == 'renewal')
        currency(row)
        decimals = digits(row, 'decimals')
        for column in ('gross', 'refunded', 'net'):
            money(row, column, decimals)
    return table


def read_timings(path):
    rows = read_csv(path, 'timings')
    unique(rows, 'sample_id')
    for row in rows:
        one_of(row, 'arm', ('none', OURS) + RIVALS + ('all',))
        one_of(row, 'step', ('checkout_page', 'place_order'))
        if not re.fullmatch(r'\d{1,7}(\.\d{1,6})?', row['ms'], re.ASCII):
            row.bad('ms', 'it must be a number of milliseconds')
        row.ms = float(row['ms'])
    return rows


def read_hosts(path):
    rows = read_csv(path, 'hosts')
    for row in rows:
        need(row, 'host')
        one_of(row, 'plugin', (OURS,) + RIVALS + ('all',))
        one_of(row, 'order_storage', ('hpos', 'posts'))
        one_of(row, 'result', ('runs', 'fails', 'not_tried'))
    return rows


# The true ad ------------------------------------------------------------------------------------------

class Truth:
    """What is true of one order: kind is google, other, none, refused, unanswered or unknown."""

    def __init__(self, kind, why='', landing=None, click=None):
        self.kind, self.why, self.landing, self.click = kind, why, landing, click

    @property
    def source(self):
        platform = self.landing['platform']
        return 'google without a gclid' if platform == 'google' else platform


def true_ad(order, landings_by_buyer, clicks):
    if order['consent'] in ('refused', 'unanswered'):
        return Truth(order['consent'])
    last = None
    for landing in landings_by_buyer.get(order['buyer'], ()):
        if landing.at <= order.at and order.at - landing.at <= timedelta(days=LOOKBACK_DAYS):
            if last is None or landing.at >= last.at:
                last = landing
    if order['consent'] == 'unknown':
        return Truth('unknown', "the buyer's consent is not known")
    if not order.moment_known and any(landing.at > order.at for landing in landings_by_buyer.get(order['buyer'], ())):
        return Truth('unknown', 'an ad landing followed its first date, and when it was last placed is not known')
    if last is None:
        return Truth('none')
    if last['is_ad'] == 'unknown':
        return Truth('unknown', 'the last landing is not proven to be this buyer coming from an ad')
    if last['click_id_type'] == 'gclid':
        click = clicks.get(last['click_id'])
        if click is None:
            return Truth('unknown', "the gclid is not in Google's click record")
        # Google's date is in the ad account's time zone, up to a day either side of UTC.
        if click.on > last.at.date() + timedelta(days=1) or click.on < order.at.date() - timedelta(days=LOOKBACK_DAYS + 1):
            return Truth('unknown', 'Google dates the click outside the 90 days, or after the landing')
        return Truth('google', landing=last, click=click)
    return Truth('other', landing=last)


LOST_BY_THE_LOG = 'an answer names a later ad click that the log ties to nobody'
TAGS_ONLY = 'an answer names, by its tags alone, an ad somebody came from whom the log ties to no buyer'
MISSED_BY_THE_LOG = "an answer names an ad click of Google's record that the log never saw"


def tags(row):
    return row['platform'], fold(row['campaign']), fold(row['content'])


def in_doubt(data, truths):
    """{order id: (why, the plugins that named the click)}, for the orders in doubt."""
    buyers_of, loose, tagged = defaultdict(set), defaultdict(list), defaultdict(list)
    for landing in data.landings:
        if not landing['buyer'] and landing['campaign']:
            tagged[tags(landing)].append(landing.at)
        if landing['click_id']:
            click = (landing['click_id_type'], landing['click_id'])
            buyers_of[click].add(landing['buyer'])
            loose[click].append(landing.at)
    out = {}
    for i, order in data.orders.items():
        truth = truths[i]
        if order.renewal or truth.kind not in ('google', 'other', 'none'):
            continue
        since = truth.landing.at if truth.landing else order.at - timedelta(days=LOOKBACK_DAYS)
        for plugin, answers in data.answers.items():
            for row in answers.get(i, []):
                click, why = (row['click_id_type'], row['click_id']), ''
                if click in buyers_of:
                    if buyers_of[click] == {''} and any(since <= at <= order.at for at in loose[click]):
                        why = LOST_BY_THE_LOG
                elif click[0] == 'gclid' and click[1] in data.clicks:
                    # Google gives a day, in the ad account's time zone.
                    if since.date() - timedelta(days=1) <= data.clicks[click[1]].on <= order.at.date() + timedelta(days=1):
                        why = MISSED_BY_THE_LOG
                # Tags fit many people's clicks, so they never set aside an ad the log does give.
                elif truth.kind == 'none' and not click[1] and any(since <= at <= order.at for at in tagged.get(tags(row), ())):
                    why = TAGS_ONLY
                if why:
                    out.setdefault(i, (why, set()))[1].add(plugin)
    return out


def fold(text):
    """A name whatever its case and however its spaces were sent: WooCommerce keeps them as plus signs."""
    return ' '.join(re.split(r'[\s+]+', text)).strip().casefold()


def same(a, b):
    return fold(a) == fold(b)


def level_google(row, click, clicks):
    """2 for the right ad, 1 for the right campaign only, 0 otherwise."""
    if row['platform'] != 'google':
        return 0
    if row['click_id_type'] == 'gclid':
        if row['click_id'] == click['gclid']:
            return 2
        named = clicks.get(row['click_id'])
        if named is None or named['campaign_id'] != click['campaign_id']:
            return 0
        return 2 if (named['ad_group_id'], named['ad_id']) == (click['ad_group_id'], click['ad_id']) else 1
    stated = row['campaign_id'] or row['campaign']
    campaign = stated == click['campaign_id'] or (click['campaign_name'] != '' and same(stated, click['campaign_name']))
    if not click['ad_id']:
        return 2 if campaign else 0
    if (row['ad_id'] or row['content']) == click['ad_id'] and (campaign or not stated):
        return 2
    return 1 if campaign else 0


def level_other(row, landing):
    """The same, where the only record is the address the buyer landed on."""
    if row['platform'] != landing['platform']:
        return 0
    if landing['click_id'] and (row['click_id_type'], row['click_id']) == (landing['click_id_type'], landing['click_id']):
        return 2

    def agrees(number, text):
        """None when the address names nothing to compare with."""
        known = [(row[number] or row[text], landing[number]), (row[text], landing[text])]
        known = [(theirs, true) for theirs, true in known if true]
        return any(same(theirs, true) for theirs, true in known) if known else None

    campaign = agrees('campaign_id', 'campaign')
    if campaign is None:
        # Only a source and medium: they are the whole of what the address says, unless it had a click id.
        return 2 if not landing['click_id'] and same(row['source'], landing['source']) and same(row['medium'], landing['medium']) else 0
    if not campaign:
        return 0
    ad = agrees('ad_id', 'content')
    if ad is None:
        return 1 if landing['click_id'] and row['click_id'] else 2
    return 2 if ad else 1


def level(rows, truth, clicks):
    """The best of a plugin's rows; -1 when it names no ad."""
    return max([level_google(r, truth.click, clicks) if truth.kind == 'google' else level_other(r, truth.landing)
                for r in rows if r['platform']], default=-1)


# Ranges -----------------------------------------------------------------------------------------------

def design_effect(values, buyers):
    """How many orders it takes to say what one order from a new buyer says."""
    n = len(values)
    if n == 0:
        return 1.0
    groups = defaultdict(list)
    for value, who in zip(values, buyers):
        groups[who].append(value)
    worst = sum(len(g) ** 2 for g in groups.values()) / n
    mean = sum(values) / n
    spread = sum((v - mean) ** 2 for v in values)
    if len(groups) < 30 or n - max(Counter(values).values()) < 10:
        return worst
    clustered = sum(sum(v - mean for v in g) ** 2 for g in groups.values()) * len(groups) / (len(groups) - 1)
    return max(1.0, clustered / (spread * n / (n - 1)))


def share_range(right, n, deff=1.0):
    """Wilson's 95% interval for a share, on n / deff orders."""
    if n == 0:
        return (0.0, 1.0)
    p, m, z2 = right / n, n / deff, Z95 ** 2
    middle = (p + z2 / (2 * m)) / (1 + z2 / m)
    half = Z95 * math.sqrt(p * (1 - p) / m + z2 / (4 * m * m)) / (1 + z2 / m)
    return (max(0.0, middle - half), min(1.0, middle + half))


def paired_range(ours_only, theirs_only, n, deff=1.0):
    """Tango's 95% score interval for the difference of two shares of the same n orders."""
    if n == 0:
        return (-1.0, 1.0)
    b, c, m = ours_only / deff, theirs_only / deff, n / deff

    def z(delta):
        big_a, big_b, big_c = 2 * m, -b - c + (2 * m - b + c) * delta, -c * delta * (1 - delta)
        q = (math.sqrt(max(0.0, big_b ** 2 - 4 * big_a * big_c)) - big_b) / (2 * big_a)
        spread = m * (2 * q + delta * (1 - delta))
        gap = b - c - m * delta
        if spread <= 1e-15:
            return 0.0 if abs(gap) < 1e-9 else math.copysign(math.inf, gap)
        return gap / math.sqrt(spread)

    def solve(target, low, high):
        for _ in range(100):
            middle = (low + high) / 2
            if z(middle) > target:
                low = middle
            else:
                high = middle
        return (low + high) / 2

    point = (b - c) / m
    return (solve(Z95, -1.0, point), solve(-Z95, point, 1.0))


def orders_needed(differing, lead, deff=1.0):
    """Judged orders for an 80% chance that the 95% range clears zero (Connor's formula)."""
    differing = min(1.0, max(differing, lead))
    root = Z95 * math.sqrt(differing) + Z80 * math.sqrt(max(0.0, differing - lead ** 2))
    return int(math.ceil(root ** 2 / lead ** 2 * deff))


# Scoring ----------------------------------------------------------------------------------------------

class Data:
    def __init__(self, directory):
        def at(name):
            return os.path.join(directory, name + '.csv')

        self.orders = read_orders(at('orders'))
        self.landings = read_landings(at('landings'))
        self.clicks = read_clicks(at('clicks'))
        self.answers = {p: read_answers(at('answers_' + p), 1 if p == OURS else MAX_RIVAL_ROWS)
                        for p in (OURS,) + RIVALS + (REFERENCE,) if p != REFERENCE or os.path.exists(at('answers_' + p))}
        self.money = {p: read_money(at('money_' + p)) for p in (OURS,) + RIVALS if p == OURS or os.path.exists(at('money_' + p))}
        self.timings = read_timings(at('timings')) if os.path.exists(at('timings')) else []
        self.hosts = read_hosts(at('hosts')) if os.path.exists(at('hosts')) else []
        self.by_buyer = defaultdict(list)
        for landing in self.landings:
            if landing['buyer']:
                self.by_buyer[landing['buyer']].append(landing)


def score(data):
    logged = {i: true_ad(o, data.by_buyer, data.clicks) for i, o in data.orders.items()}
    doubt = in_doubt(data, logged)
    result = tally(data, {i: Truth('unknown', doubt[i][0]) if i in doubt else t for i, t in logged.items()})
    over = [i for i in doubt if logged[i].kind == 'google' and data.orders[i].counted]
    result['in_doubt'] = {'orders': len(doubt), 'with_an_older_ad': len(over), 'named_by': dict(Counter(p for _, named in doubt.values() for p in named))}
    if over:
        result['in_doubt']['by_the_log_alone'] = alone = tally(data, logged)
        result['verdict'] = agreed(result['verdict'], alone['verdict'])
    return result


def agreed(one, other):
    """The verdict both reach; where they differ it hangs on orders nobody can judge."""
    for name, part in one['parts'].items():
        if part['verdict'] != other['parts'][name]['verdict']:
            part.update(verdict='NOT ENOUGH DATA', hangs_on_doubt=True)
    one['overall'] = overall(one['parts'])
    return one


def overall(parts):
    said = {p['verdict'] for p in parts.values()}
    return next((v for v in ('FAIL', 'NOT ENOUGH DATA') if v in said), 'PASS')


def tally(data, truths):
    """Every figure, given the truth about each order."""
    scored = [i for i, o in data.orders.items() if o.counted and not o.renewal]
    of_kind = {k: [i for i in scored if truths[i].kind == k] for k in ('google', 'other', 'none', 'refused', 'unanswered', 'unknown')}
    times = [data.orders[i].at.strftime('%Y-%m-%dT%H:%M:%SZ') for i in scored]
    result = {
        'orders': len(data.orders), 'scored_orders': len(scored),
        'first_order': min(times, default=None), 'last_order': max(times, default=None),
        'truth': {k: len(v) for k, v in of_kind.items()},
        'unknown_because': dict(Counter(truths[i].why for i in of_kind['unknown'])),
        'landings': len(data.landings), 'landings_tied_to_a_buyer': sum(1 for l in data.landings if l['buyer']),
        'plugins': {}, 'against': {}, 'sources': {},
    }
    buyers_of = defaultdict(set)
    for landing in data.landings:
        if landing['click_id'] and landing['buyer']:
            buyers_of[landing['click_id_type'], landing['click_id']].add(landing['buyer'])
    said_yes = {o['buyer'] for o in data.orders.values() if o['consent'] == 'granted'}
    google = of_kind['google']
    buyers = [data.orders[i]['buyer'] for i in google]
    levels = {}
    for plugin, answers in data.answers.items():
        got = levels[plugin] = {i: level(answers.get(i, []), truths[i], data.clicks) for i in google + of_kind['other']}
        values = [int(got[i] == 2) for i in google]
        names_ad = {i for i, rows in answers.items() if any(r['platform'] for r in rows)}
        result['plugins'][plugin] = {
            'judged': len(google), 'right_ad': sum(values),
            'share': sum(values) / len(google) if google else None,
            'share_range': share_range(sum(values), len(google), design_effect(values, buyers)),
            'right_campaign': sum(1 for i in google if got[i] >= 1),
            'wrong_ad': sum(1 for i in google if got[i] in (0, 1)),
            'no_answer': sum(1 for i in google if got[i] == -1),
            'named_an_ad_without_a_recorded_click': sum(1 for i in of_kind['none'] if i in names_ad),
            'named_an_ad_after_refusal': sum(1 for i, t in truths.items() if t.kind == 'refused' and i in names_ad),
            'named_an_ad_without_an_answer': sum(1 for i, t in truths.items() if t.kind == 'unanswered' and i in names_ad),
            'and_the_buyer_said_yes_elsewhere': sum(1 for i, t in truths.items() if t.kind in ('refused', 'unanswered') and i in names_ad and data.orders[i]['buyer'] in said_yes),
            'named_another_buyers_click': sum(1 for i in scored if any(
                buyers_of.get((r['click_id_type'], r['click_id']), {data.orders[i]['buyer']}).isdisjoint({data.orders[i]['buyer']}) for r in answers.get(i, []))),
            'renewals': renewal_ads(data, truths, answers),
            'money': money_check(data, plugin) if plugin != REFERENCE else None,
        }
    for source in sorted({truths[i].source for i in of_kind['other']}):
        these = [i for i in of_kind['other'] if truths[i].source == source]
        result['sources'][source] = {'judged': len(these), 'right_ad': {p: sum(1 for i in these if levels[p][i] == 2) for p in levels}}
    for rival in RIVALS:
        result['against'][rival] = compare(google, buyers, levels[OURS], levels[rival], 2)
        result['against'][rival]['campaign_level'] = compare(google, buyers, levels[OURS], levels[rival], 1)
    result['checkout_time'] = checkout_time(data.timings)
    result['hosts'] = {p: dict(Counter(r['result'] for r in data.hosts if r['plugin'] == p)) for p in (OURS,) + RIVALS}
    result['verdict'] = verdict(result)
    return result


def compare(google, buyers, ours, theirs, at_least):
    pairs = [(int(ours[i] >= at_least), int(theirs[i] >= at_least)) for i in google]
    n = len(pairs)
    ours_only, theirs_only = pairs.count((1, 0)), pairs.count((0, 1))
    deff = design_effect([a - b for a, b in pairs], buyers)
    return {
        'judged': n, 'ours_only': ours_only, 'theirs_only': theirs_only, 'design_effect': deff,
        'difference': (ours_only - theirs_only) / n if n else None, 'range': paired_range(ours_only, theirs_only, n, deff),
        'orders_needed': max(MIN_JUDGED, orders_needed((ours_only + theirs_only) / n if n else 0.2, SMALLEST_WIN, deff)),
    }


def renewal_ads(data, truths, answers):
    """A renewal belongs to the ad that brought the first order, however long ago that was."""
    out = {'judged': 0, 'right_ad': 0, 'not_judged': 0}
    for i, order in data.orders.items():
        if order.renewal and order.counted:
            truth = truths.get(order['original_order_id'])
            if truth is None or truth.kind not in ('google', 'other'):
                out['not_judged'] += 1
            else:
                out['judged'] += 1
                out['right_ad'] += level(answers.get(i, []), truth, data.clicks) == 2
    return out


def money_check(data, plugin):
    """Every order's money against the store's, to the cent. Prosper202 must report all of them."""
    table, answers, errors, wrong, missing = data.money.get(plugin), data.answers[plugin], [], 0, 0
    for i, order in data.orders.items():
        found = []
        stated = [r for r in answers.get(i, []) if r['net']]
        for row in stated:
            if row['currency'] != order['currency'] or Decimal(row['net']) != order.net:
                found.append('the answers file says %s %s, the store %s %s' % (row['currency'], row['net'], order['currency'], order['net']))
        row = table.get(i) if table is not None else None
        if row is not None:
            expected = dict(order, kind='renewal' if order.renewal else 'order')
            found += ['%s is %s, the store says %s' % (c, row[c] or 'blank', expected[c] or 'blank')
                      for c in HEADERS['money'].split(',')[1:] if row[c] != expected[c]]
        elif plugin == OURS:
            found.append('no money row')
        if row is None and not stated:
            missing += 1
        elif found:
            wrong += 1
        errors += ['order %s: %s' % (i, what) for what in found]
    if plugin == OURS:
        errors += ['order %s: it is in the %s file, and the store has no such order' % (i, name)
                   for name, rows in (('money', table), ('answers', answers)) for i in rows if i not in data.orders]
    return {'orders': len(data.orders), 'wrong': wrong, 'not_reported': missing, 'errors': errors,
            'refunded_orders': sum(1 for o in data.orders.values() if o.refunded > 0),
            'renewals': sum(1 for o in data.orders.values() if o.renewal)}


def median(values):
    values = sorted(values)
    middle = len(values) // 2
    return values[middle] if len(values) % 2 else (values[middle - 1] + values[middle]) / 2


def checkout_time(timings):
    out = {}
    for step in ('checkout_page', 'place_order'):
        arms = defaultdict(list)
        for row in timings:
            if row['step'] == step:
                arms[row['arm']].append(row.ms)
        base = arms.get('none', [])
        for arm, values in sorted(arms.items()):
            line = out.setdefault(step, {})[arm] = {'samples': len(values), 'median_ms': median(values)}
            if arm != 'none' and min(len(values), len(base)) >= MIN_TIMINGS:
                dice = random.Random(202)
                draws = sorted(median(dice.choices(values, k=len(values))) - median(dice.choices(base, k=len(base))) for _ in range(2000))
                line['added_ms'] = median(values) - median(base)
                line['added_range'] = (draws[50], draws[1949])
    return out


def verdict(result):
    parts = {}
    ours = result['plugins'][OURS]
    days = 0.0
    if result['first_order']:
        first, last = (datetime.strptime(result[k], '%Y-%m-%dT%H:%M:%SZ') for k in ('first_order', 'last_order'))
        days = (last - first).total_seconds() / 86400
    enough = ours['judged'] >= MIN_JUDGED and days >= MIN_DAYS
    for rival in RIVALS:
        versus = result['against'][rival]
        low, high = versus['range']
        if not enough:
            say = 'NOT ENOUGH DATA'
        elif low > 0:
            say = 'PASS'
        elif high < 0 or versus['judged'] >= versus['orders_needed']:
            say = 'FAIL'
        else:
            say = 'NOT ENOUGH DATA'
        parts['more right ads than ' + NAMES[rival]] = {'verdict': say, 'orders_needed': versus['orders_needed'], 'orders_judged': ours['judged']}
    say = ('PASS' if ours['share'] >= TARGET_SHARE else 'FAIL') if enough else \
        'FAIL' if ours['share_range'][1] < TARGET_SHARE else 'NOT ENOUGH DATA'
    parts['95% of orders after an ad click carry the right ad'] = {'verdict': say, 'orders_needed': MIN_JUDGED, 'orders_judged': ours['judged']}
    cash = ours['money']
    say = 'FAIL' if cash['errors'] else \
        'PASS' if cash['refunded_orders'] >= MIN_REFUNDS and cash['renewals'] >= MIN_RENEWALS else 'NOT ENOUGH DATA'
    parts['every refund and renewal right to the cent'] = {
        'verdict': say, 'refunds_needed': MIN_REFUNDS, 'refunds_seen': cash['refunded_orders'],
        'renewals_needed': MIN_RENEWALS, 'renewals_seen': cash['renewals']}
    return {'overall': overall(parts), 'days': days, 'parts': parts}


# Words ------------------------------------------------------------------------------------------------

def percent(value):
    return 'n/a' if value is None else '%.1f%%' % (100 * value)


def points(value):
    return 'n/a' if value is None else '%+.1f' % (100 * value)


def report(result, generated=False):
    out = []
    say = out.append
    if generated:
        say('GENERATED ORDERS. They find bugs. They are not a result and must not be quoted as one.\n')
    say('VERDICT: %s%s' % (result['verdict']['overall'], ' (on generated orders)' if generated else ''))
    for name, part in result['verdict']['parts'].items():
        line = '  %-52s %s' % (name, part['verdict'])
        if part.get('hangs_on_doubt'):
            line += ' (it hangs on %d orders in doubt)' % result['in_doubt']['with_an_older_ad']
        elif part['verdict'] == 'NOT ENOUGH DATA' and 'orders_needed' in part:
            line += ' (%d judged orders over %.0f days; needs %d over 14)' % (part['orders_judged'], result['verdict']['days'], part['orders_needed'])
        elif part['verdict'] == 'NOT ENOUGH DATA':
            line += ' (%d refunds, needs %d; %d renewals, needs %d)' % (part['refunds_seen'], part['refunds_needed'], part['renewals_seen'], part['renewals_needed'])
        say(line)
    kinds = result['truth']
    say('\nOrders: %d in the store, %d scored, %s to %s.' % (result['orders'], result['scored_orders'], result['first_order'], result['last_order']))
    say("  %d followed an ad click in Google's record, %d an ad elsewhere, %d no recorded ad click, %d refused consent, %d never answered the banner, %d unknown." % (
        kinds['google'], kinds['other'], kinds['none'], kinds['refused'], kinds['unanswered'], kinds['unknown']))
    for why, count in sorted(result['unknown_because'].items()):
        say('    unknown, %d: %s' % (count, why))
    doubt = result['in_doubt']
    if doubt['orders']:
        say('  In doubt, %d orders, by what %s named. In %d of them the log gives an older Google ad.' % (
            doubt['orders'], ', '.join('%s (%d)' % (NAMES[p], n) for p, n in sorted(doubt['named_by'].items())), doubt['with_an_older_ad']))
    if 'by_the_log_alone' in doubt:
        alone = doubt['by_the_log_alone']
        say("  With the log's word taken for those: %s; less %s." % (
            ', '.join('%s %s' % (NAMES[p], percent(v['share'])) for p, v in alone['plugins'].items()),
            ', less '.join('%s %s (%s to %s)' % (NAMES[r], points(v['difference']), points(v['range'][0]), points(v['range'][1])) for r, v in alone['against'].items())))
    say('\n%-18s%-11s%-18s%-16s%-10s%-11s%-11s%s' % ('Google orders', 'right ad', '95% range', 'right campaign', 'wrong ad', 'no answer', 'net wrong', 'net not reported'))
    for plugin, p in result['plugins'].items():
        cash = p['money'] or {'wrong': '-', 'not_reported': '-'}
        say('  %-16s%-11s%-18s%-16s%-10s%-11s%-11s%s' % (
            NAMES[plugin], percent(p['share']), '%s to %s' % tuple(percent(v) for v in p['share_range']),
            percent(p['right_campaign'] / p['judged'] if p['judged'] else None), p['wrong_ad'], p['no_answer'], cash['wrong'], cash['not_reported']))
    say('\nProsper202 less each rival over the same orders, in points:')
    for rival, v in result['against'].items():
        c = v['campaign_level']
        say('  %-16s%s (95%% range %s to %s); right with Prosper202 alone %d, with the rival alone %d; at campaign level %s (%s to %s)' % (
            NAMES[rival], points(v['difference']), points(v['range'][0]), points(v['range'][1]), v['ours_only'], v['theirs_only'],
            points(c['difference']), points(c['range'][0]), points(c['range'][1])))
    if result['sources']:
        say('\nOther sources, right ad by plugin. Judged by the access log, not by the ad platform:')
        for source, s in result['sources'].items():
            say('  %-24s%d orders: %s' % (source, s['judged'], ', '.join('%s %d' % (NAMES[p], k) for p, k in s['right_ad'].items())))
    say('')
    for plugin, p in result['plugins'].items():
        facts = []
        if p['named_an_ad_without_a_recorded_click']:
            facts.append('named an ad on %d orders with no recorded ad click' % p['named_an_ad_without_a_recorded_click'])
        if p['named_an_ad_after_refusal']:
            facts.append('named an ad on %d orders whose buyer refused consent' % p['named_an_ad_after_refusal'])
        if p['named_an_ad_without_an_answer']:
            facts.append('named an ad on %d orders whose buyer never answered the banner' % p['named_an_ad_without_an_answer'])
        if p['and_the_buyer_said_yes_elsewhere']:
            facts.append('on %d of these the buyer had said yes with another order' % p['and_the_buyer_said_yes_elsewhere'])
        if p['named_another_buyers_click']:
            facts.append('named, on %d orders, a click the log ties to another buyer' % p['named_another_buyers_click'])
        if p['renewals']['judged']:
            facts.append('gave %d of %d renewals the ad that began them' % (p['renewals']['right_ad'], p['renewals']['judged']))
        if facts:
            say('%s %s.' % (NAMES[plugin], '; '.join(facts)))
    errors = result['plugins'][OURS]['money']['errors']
    if errors:
        say("\nProsper202's money errors (%d):" % len(errors))
        out.extend('  ' + line for line in errors[:20])
        if len(errors) > 20:
            say('  and %d more; --json writes them all' % (len(errors) - 20))
    for step, arms in result['checkout_time'].items():
        say('\nTime of %s:' % step.replace('_', ' '))
        for arm, t in arms.items():
            added = ', adds %+.0f ms (95%% range %+.0f to %+.0f)' % ((t['added_ms'],) + t['added_range']) if 'added_ms' in t else \
                '' if arm == 'none' else ', too few samples to compare'
            say('  %-16smedian %.0f ms of %d%s' % (NAMES[arm], t['median_ms'], t['samples'], added))
    if any(result['hosts'].values()):
        say('\nHosts: ' + '; '.join('%s runs on %d of %d tried' % (NAMES[p], h.get('runs', 0), h.get('runs', 0) + h.get('fails', 0))
                                    for p, h in result['hosts'].items()))
    return '\n'.join(out)


def main(argv=None):
    parser = argparse.ArgumentParser(description='Scores the exam files described in FORMAT.md.')
    parser.add_argument('directory')
    parser.add_argument('--json', metavar='FILE', help='also write every figure to FILE')
    parser.add_argument('--generated', action='store_true', help='mark the output as made from generated orders')
    options = parser.parse_args(argv)
    try:
        result = score(Data(options.directory))
    except InputError as error:
        print('CANNOT SCORE: %s' % error, file=sys.stderr)
        return 2
    print(report(result, options.generated))
    if options.json:
        with open(options.json, 'w', encoding='utf-8') as handle:
            json.dump(dict(result, generated=options.generated), handle, indent=1, sort_keys=True)
            handle.write('\n')
    return {'PASS': 0, 'FAIL': 1, 'NOT ENOUGH DATA': 3}[result['verdict']['overall']]


if __name__ == '__main__':
    sys.exit(main())
