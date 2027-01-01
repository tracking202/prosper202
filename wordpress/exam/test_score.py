"""python3 -m unittest test_score (from this directory)"""
import contextlib
import csv
import io
import math
import os
import random
import shutil
import tempfile
import unittest
from datetime import datetime, timedelta, timezone

import score as s

START = datetime(2027, 3, 1, 12, 0, 0, tzinfo=timezone.utc)


def stamp(moment):
    return moment.strftime('%Y-%m-%dT%H:%M:%SZ')


def who(n):
    return '%064x' % n


class Exam:
    """A store in memory, written out as the scorer's files."""

    def __init__(self):
        self.files = {k: [] for k in ('orders', 'landings', 'clicks', 'answers_prosper202', 'answers_pixelyoursite',
                                      'answers_pixelmanager', 'money_prosper202')}

    def add(self, name, **values):
        header = s.HEADERS[name.split('_')[0]].split(',')
        assert not set(values) - set(header), values
        self.files.setdefault(name, []).append({c: str(values.get(c, '')) for c in header})
        return self.files[name][-1]

    def order(self, number, buyer=None, at=None, gross='10.00', refunded='0.00', net=None, placed=True, **more):
        decimals = int(more.get('decimals', 2))
        status = more.get('status', 'processing')
        counted = 'no' if status in s.NOT_COUNTED else 'yes'
        if net is None:
            net = '%.*f' % (decimals, float(gross) - float(refunded) if counted == 'yes' else 0)
        row = dict(order_id=number, buyer=who(number if buyer is None else buyer), created_at=stamp(at or START), currency='USD', decimals=2,
                   placed_at='' if not placed else stamp(at or START if placed is True else placed),
                   gross=gross, refunded=refunded, net=net, status=status, counted=counted, is_renewal='no', consent='granted')
        row.update(more)
        self.add('orders', **row)
        self.add('money_prosper202', order_id=number, kind='renewal' if row['is_renewal'] == 'yes' else 'order',
                 **{c: row.get(c, '') for c in ('original_order_id', 'currency', 'decimals', 'gross', 'refunded', 'net')})

    def google(self, number, ad=1, buyer=None, at=None, **more):
        gclid = more.pop('click_id', 'G%d' % number)
        at = at or START - timedelta(hours=1)
        self.add('landings', landing_id='L%d-%s' % (number, gclid), landed_at=stamp(at), buyer=who(number if buyer is None else buyer),
                 is_ad='yes', platform='google', click_id_type='gclid', click_id=gclid, **more)
        if not any(c['gclid'] == gclid for c in self.files['clicks']):
            self.add('clicks', gclid=gclid, click_date=at.date(), campaign_id=10 + ad, campaign_name='Name %d' % ad, ad_group_id=20 + ad, ad_id=30 + ad)
        return gclid

    def answer(self, plugin, number, gclid=None, **more):
        if gclid:
            more = dict(platform='google', click_id_type='gclid', click_id=gclid, **more)
        self.add('answers_' + plugin, order_id=number, **more)

    def write(self, directory):
        for name, rows in self.files.items():
            header = s.HEADERS[name.split('_')[0]].split(',')
            with open(os.path.join(directory, name + '.csv'), 'w', encoding='utf-8', newline='') as handle:
                out = csv.DictWriter(handle, header)
                out.writeheader()
                out.writerows(rows)


class Case(unittest.TestCase):
    def setUp(self):
        self.dir = tempfile.mkdtemp()
        self.addCleanup(shutil.rmtree, self.dir)
        self.exam = Exam()

    def score(self):
        self.exam.write(self.dir)
        return s.score(s.Data(self.dir))

    def refuses(self, *words):
        self.exam.write(self.dir)
        with self.assertRaises(s.InputError) as caught:
            s.Data(self.dir)
        for word in words:
            self.assertIn(word, str(caught.exception))


class TheTrueAd(Case):
    def right(self, plugin='prosper202'):
        return self.score()['plugins'][plugin]['right_ad']

    def truth(self, number='1'):
        self.exam.write(self.dir)
        data = s.Data(self.dir)
        return s.true_ad(data.orders[number], data.by_buyer, data.clicks)

    def test_an_order_taken_up_again_is_judged_by_its_last_placing(self):
        for placed, want in ((START, 'G1'), (START + timedelta(hours=20), 'G2'), (START + timedelta(hours=2), 'G1')):
            self.exam = Exam()
            self.exam.google(1, buyer=1, at=START - timedelta(hours=1))
            self.exam.google(2, ad=2, buyer=1, at=START + timedelta(hours=19))
            self.exam.order(1, placed=placed)
            self.assertEqual(self.truth().click['gclid'], want, placed)

    def test_ninety_days_count_from_the_last_placing(self):
        self.exam.google(1, at=START - timedelta(days=89))
        self.exam.order(1, placed=START + timedelta(days=2))
        self.assertEqual(self.truth().kind, 'none')

    def test_an_unknown_placing_matters_only_when_an_ad_followed_the_first_date(self):
        self.exam.google(1)
        self.exam.order(1, placed=False)
        self.exam.google(2)
        self.exam.google(3, buyer=2, at=START + timedelta(hours=3))
        self.exam.order(2, placed=False)
        self.assertEqual([self.truth(i).kind for i in '12'], ['google', 'unknown'])

    def test_the_last_landing_before_the_order_wins(self):
        self.exam.order(1)
        self.exam.google(1, ad=1, at=START - timedelta(days=3), click_id='first')
        self.exam.google(1, ad=2, at=START - timedelta(days=2), click_id='last')
        self.exam.google(1, ad=3, at=START + timedelta(seconds=1), click_id='after')
        self.assertEqual(self.truth().click['gclid'], 'last')

    def test_landings_are_read_by_time_not_by_line(self):
        self.exam.order(1)
        self.exam.google(1, at=START - timedelta(days=2), click_id='last')
        self.exam.google(1, at=START - timedelta(days=3), click_id='first')
        self.assertEqual(self.truth().click['gclid'], 'last')

    def test_ninety_days_to_the_second(self):
        self.exam.order(1)
        self.exam.google(1, at=START - timedelta(days=90))
        self.assertEqual(self.truth().kind, 'google')
        self.exam.files['landings'][0]['landed_at'] = stamp(START - timedelta(days=90, seconds=1))
        self.assertEqual(self.truth().kind, 'none')

    def test_what_makes_an_order_unknown(self):
        for change, why in (
            (lambda e: e.files['clicks'].clear(), 'not in Google'),
            (lambda e: e.files['landings'][0].update(is_ad='unknown'), 'not proven'),
            (lambda e: e.files['orders'][0].update(consent='unknown'), 'consent'),
            (lambda e: e.files['clicks'][0].update(click_date=(START + timedelta(days=5)).date()), 'outside'),
            (lambda e: e.files['clicks'][0].update(click_date=(START - timedelta(days=120)).date()), 'outside'),
        ):
            self.exam = Exam()
            self.exam.order(1)
            gclid = self.exam.google(1)
            self.exam.answer('prosper202', 1, gclid)
            change(self.exam)
            truth = self.truth()
            self.assertEqual(truth.kind, 'unknown')
            self.assertIn(why, truth.why)
            result = self.score()
            self.assertEqual(result['plugins']['prosper202']['judged'], 0)
            self.assertEqual(result['plugins']['prosper202']['right_ad'], 0)

    def test_an_unproven_last_landing_is_not_skipped_for_an_older_one(self):
        self.exam.order(1)
        self.exam.google(1, at=START - timedelta(days=3))
        self.exam.add('landings', landing_id='x', landed_at=stamp(START - timedelta(days=1)), buyer=who(1), is_ad='unknown',
                      platform='meta', click_id_type='fbclid', click_id='F')
        self.assertEqual(self.truth().kind, 'unknown')

    def test_refusal_and_no_click(self):
        self.exam.order(1, consent='refused')
        self.exam.order(2)
        self.exam.answer('prosper202', 1, self.exam.google(1))
        self.exam.answer('prosper202', 2, 'G1')
        ours = self.score()['plugins']['prosper202']
        self.assertEqual((ours['judged'], ours['named_an_ad_after_refusal'], ours['named_an_ad_without_a_recorded_click']), (0, 1, 1))

    def test_orders_that_are_not_counted_and_renewals_are_not_scored(self):
        self.exam.order(1, status='cancelled')
        self.exam.order(2)
        self.exam.order(3, buyer=2, is_renewal='yes', original_order_id=2, at=START + timedelta(days=30))
        self.exam.google(1)
        gclid = self.exam.google(2)
        self.exam.answer('prosper202', 2, gclid)
        self.exam.answer('prosper202', 3, gclid)
        result = self.score()
        self.assertEqual(result['plugins']['prosper202']['judged'], 1)
        self.assertEqual(result['plugins']['prosper202']['renewals'], {'judged': 1, 'right_ad': 1, 'not_judged': 0})

    def test_what_counts_as_the_right_ad(self):
        self.exam.order(1)
        self.exam.google(1, ad=1, click_id='mine')
        self.exam.add('clicks', gclid='same-ad', click_date='2027-02-01', campaign_id=11, campaign_name='Name 1', ad_group_id=21, ad_id=31)
        self.exam.add('clicks', gclid='same-campaign', click_date='2027-02-01', campaign_id=11, campaign_name='Name 1', ad_group_id=21, ad_id=99)
        self.exam.add('clicks', gclid='other', click_date='2027-02-01', campaign_id=12, campaign_name='Name 2', ad_group_id=22, ad_id=31)
        for row, want in (
            (dict(click_id_type='gclid', click_id='mine'), 2),
            (dict(click_id_type='gclid', click_id='same-ad'), 2),
            (dict(click_id_type='gclid', click_id='same-campaign'), 1),
            (dict(click_id_type='gclid', click_id='MINE'), 0),
            (dict(click_id_type='gclid', click_id='other', campaign_id=11, ad_id=31), 0),
            (dict(campaign_id=11, ad_id=31), 2),
            (dict(campaign='11', content='31'), 2),
            (dict(campaign='name 1', content='31'), 2),
            (dict(ad_id=31), 2),
            (dict(campaign_id=12, ad_id=31), 0),
            (dict(campaign='name 1'), 1),
            (dict(campaign='11', content='red mug'), 1),
            (dict(source='google', medium='cpc'), 0),
            (dict(click_id_type='gbraid', click_id='mine'), 0),
        ):
            self.exam.files['answers_pixelyoursite'] = []
            self.exam.answer('pixelyoursite', 1, platform='google', **row)
            theirs = self.score()['plugins']['pixelyoursite']
            self.assertEqual((theirs['right_ad'], theirs['right_campaign']), (int(want == 2), int(want >= 1)), row)

    def test_a_campaign_is_enough_where_google_names_no_ad(self):
        self.exam.order(1)
        self.exam.google(1)
        self.exam.files['clicks'][0].update(ad_group_id='', ad_id='')
        self.exam.answer('pixelyoursite', 1, platform='google', campaign='11')
        self.assertEqual(self.right('pixelyoursite'), 1)

    def test_a_rival_is_right_when_any_of_its_rows_is(self):
        self.exam.order(1)
        gclid = self.exam.google(1)
        self.exam.answer('pixelyoursite', 1, platform='meta', source='facebook.com')
        self.exam.answer('pixelyoursite', 1, gclid)
        self.assertEqual(self.right('pixelyoursite'), 1)

    def test_names_match_however_their_spaces_were_sent(self):
        for one, two, want in (('Shelves+US', 'shelves  us', True), ('50% + gift', '50%+++gift', True), ('Shelves US', 'ShelvesUS', False), ('', 'x', False)):
            self.assertEqual(s.same(one, two), want, (one, two))

    def test_other_sources_are_reported_apart(self):
        landing = dict(landed_at=stamp(START - timedelta(hours=1)), is_ad='yes')
        for number, more, answers in (
            (1, dict(platform='meta', click_id_type='fbclid', click_id='F', source='facebook', medium='paid', campaign='Spring'),
             ((dict(click_id_type='fbclid', click_id='F'), 1), (dict(campaign='spring'), 1), (dict(campaign='summer'), 0), (dict(source='facebook'), 0))),
            (2, dict(platform='google', click_id_type='wbraid', click_id='W'),
             ((dict(click_id_type='wbraid', click_id='W'), 1), (dict(click_id_type='wbraid', click_id='w'), 0), (dict(source='google', medium='cpc'), 0))),
            (3, dict(platform='other', source='partner.example', medium='cpc'),
             ((dict(source='partner.example', medium='cpc'), 1), (dict(source='partner.example', medium='email'), 0))),
            (4, dict(platform='tiktok', campaign='C', content='A', source='tiktok'),
             ((dict(campaign='C', content='A'), 1), (dict(campaign='C', content='B'), 0), (dict(campaign='C'), 0))),
        ):
            for answer, want in answers:
                self.exam = Exam()
                self.exam.order(number)
                self.exam.add('landings', landing_id=number, buyer=who(number), **landing, **more)
                self.exam.answer('prosper202', number, platform=more['platform'], **answer)
                result = self.score()
                self.assertEqual(result['plugins']['prosper202']['judged'], 0)
                name = 'google without a gclid' if more['platform'] == 'google' else more['platform']
                self.assertEqual(result['sources'][name], {'judged': 1, 'right_ad': {'prosper202': want, 'pixelyoursite': 0, 'pixelmanager': 0}}, (more, answer))


class Money(Case):
    def errors(self):
        return self.score()['plugins']['prosper202']['money']['errors']

    def test_right_to_the_cent(self):
        self.exam.order(1, gross='100.10', refunded='0.01')
        self.exam.order(2, gross='1990', refunded='0', currency='JPY', decimals=0)
        self.exam.order(3, gross='1.990', refunded='0.005', currency='KWD', decimals=3)
        self.exam.order(4, gross='5.00', status='cancelled')
        self.assertEqual(self.errors(), [])
        self.exam.files['money_prosper202'][0]['net'] = '100.10'
        self.assertEqual(self.errors(), ['order 1: net is 100.10, the store says 100.09'])

    def test_missing_extra_and_wrong_rows(self):
        self.exam.order(1)
        self.exam.order(2, is_renewal='yes', original_order_id=1)
        self.exam.files['money_prosper202'][1]['original_order_id'] = '7'
        self.exam.files['money_prosper202'].pop(0)
        self.exam.add('money_prosper202', order_id=9, kind='order', currency='USD', decimals=2, gross='1.00', refunded='0.00', net='1.00')
        self.exam.answer('prosper202', 2, currency='EUR', net='10.00')
        found = '\n'.join(self.errors())
        for words in ('order 1: no money row', 'order 2: original_order_id is 7', 'order 9: it is in the money file', 'says EUR 10.00'):
            self.assertIn(words, found)

    def test_a_rival_that_reports_no_money_is_counted_not_refused(self):
        self.exam.order(1)
        self.exam.order(2, gross='9.00', refunded='2.00')
        self.exam.answer('pixelmanager', 2, currency='USD', net='9')
        cash = self.score()['plugins']['pixelmanager']['money']
        self.assertEqual((cash['wrong'], cash['not_reported']), (1, 1))


class StrictInput(Case):
    def setUp(self):
        super().setUp()
        self.exam.order(1)
        self.exam.answer('prosper202', 1, self.exam.google(1), clicked_at=stamp(START), currency='USD', net='10.00')

    def test_each_bad_value_is_named(self):
        for name, column, value in (
            ('orders', 'order_id', ''), ('orders', 'buyer', 'ann@example.test'), ('orders', 'created_at', '2027-02-30T00:00:00Z'), ('orders', 'placed_at', '2027-02-01T00:00:00Z'), ('orders', 'placed_at', 'never'),
            ('orders', 'created_at', '2027-03-01 12:00:00'), ('orders', 'gross', '10'), ('orders', 'gross', '10.0'), ('orders', 'gross', '-1.00'),
            ('orders', 'gross', '1,000.00'), ('orders', 'gross', 'NaN'), ('orders', 'gross', '1e3'), ('orders', 'refunded', '11.00'),
            ('orders', 'net', '9.99'), ('orders', 'currency', 'usd'), ('orders', 'decimals', '5'), ('orders', 'decimals', ''),
            ('orders', 'status', 'wc-processing'), ('orders', 'status', 'checkout-draft'), ('orders', 'counted', 'no'), ('orders', 'counted', 'YES'),
            ('orders', 'original_order_id', '5'), ('orders', 'consent', ''), ('orders', 'gross', ' 10.00'), ('orders', 'gross', '１0.00'),
            ('landings', 'landed_at', ''), ('landings', 'is_ad', 'no'), ('landings', 'platform', 'bing'), ('landings', 'platform', 'meta'),
            ('landings', 'click_id', ''), ('landings', 'click_id_type', 'GCLID'), ('landings', 'ad_id', 'x'), ('landings', 'buyer', 'AB'),
            ('clicks', 'campaign_id', ''), ('clicks', 'click_date', '1/3/2027'), ('clicks', 'gclid', ''),
            ('answers_prosper202', 'platform', ''), ('answers_prosper202', 'net', ''), ('answers_prosper202', 'net', '-3.00'), ('answers_prosper202', 'clicked_at', 'now'),
            ('money_prosper202', 'kind', 'refund'), ('money_prosper202', 'net', ''), ('money_prosper202', 'original_order_id', '4'),
        ):
            row = self.exam.files[name][0]
            kept, row[column] = row[column], value
            with self.subTest(name=name, column=column, value=value):
                self.refuses(name + '.csv line 2', 'column ')
            row[column] = kept
        self.score()

    def test_repeats(self):
        for name in ('orders', 'landings', 'clicks', 'answers_prosper202', 'money_prosper202'):
            self.exam.files[name].append(dict(self.exam.files[name][0]))
            self.refuses(name + '.csv line 3')
            self.exam.files[name].pop()

    def test_a_rival_has_at_most_six_rows(self):
        for _ in range(6):
            self.exam.answer('pixelmanager', 1, 'x')
        self.score()
        self.exam.answer('pixelmanager', 1, 'x')
        self.refuses('answers_pixelmanager.csv line 8')

    def test_broken_files(self):
        self.exam.write(self.dir)
        path = os.path.join(self.dir, 'clicks.csv')
        header = s.HEADERS['clicks']
        for content, words in (
            (b'', 'empty'), (b'\xef\xbb\xbf' + header.encode() + b'\n', 'header'), (header.replace('gclid', 'id').encode() + b'\n', 'header'),
            (header.encode() + b'\nG1,2027-03-01,1\n', '3 columns'), (header.encode() + b'\n\n', 'line 2'), (header.encode() + b'\n\xff,,,,,\n', 'UTF-8'),
            (header.encode() + b'\n"G1,2027-03-01,1,,,\n', 'line'), (header.encode() + b'\nG\x01,2027-03-01,1,,,\n', 'control'),
        ):
            with open(path, 'wb') as handle:
                handle.write(content)
            with self.assertRaises(s.InputError, msg=content) as caught:
                s.Data(self.dir)
            self.assertIn(words, str(caught.exception))
            self.assertIn('clicks.csv', str(caught.exception))
        os.remove(path)
        with self.assertRaises(s.InputError):
            s.Data(self.dir)

    def test_the_command_says_what_it_could_not_read(self):
        self.exam.files['orders'][0]['gross'] = '?'
        self.exam.write(self.dir)
        errors = io.StringIO()
        with contextlib.redirect_stderr(errors), contextlib.redirect_stdout(io.StringIO()):
            self.assertEqual(s.main([self.dir]), 2)
        self.assertIn('orders.csv line 2, column gross', errors.getvalue())


class InDoubt(Case):
    """The log loses a buyer whose network changes. What a plugin then names is neither right nor invented."""

    def setUp(self):
        super().setUp()
        self.exam.order(1)

    def loose(self, name, at=None, **more):
        at = at or START - timedelta(hours=2)
        row = dict(landing_id='loose-' + name, landed_at=stamp(at), buyer='', is_ad='yes', platform='google', click_id_type='gclid', click_id=name)
        self.exam.add('landings', **dict(row, **more))
        self.exam.add('clicks', gclid=name, click_date=at.date(), campaign_id=77, ad_group_id=78, ad_id=79)

    def kinds(self):
        result = self.score()
        return {k: n for k, n in result['truth'].items() if n}, result

    def test_a_click_tied_to_nobody_is_unknown_whoever_names_it(self):
        for plugin in ('prosper202', 'pixelyoursite', 'pixelmanager'):
            self.exam = Exam()
            self.exam.order(1)
            self.loose('lost')
            self.assertEqual(self.kinds()[0], {'none': 1})
            self.exam.answer(plugin, 1, 'lost')
            kinds, result = self.kinds()
            self.assertEqual((kinds, result['in_doubt']['named_by']), ({'unknown': 1}, {plugin: 1}))
            self.assertEqual(result['unknown_because'], {s.LOST_BY_THE_LOG: 1})
            self.assertEqual(result['plugins'][plugin]['named_an_ad_without_a_recorded_click'], 0)

    def test_only_a_click_that_could_be_this_orders_ad(self):
        self.exam.google(1, at=START - timedelta(days=5))
        for name, at in (('before the known ad', START - timedelta(days=6)), ('after the order', START + timedelta(seconds=1))):
            self.exam.files['answers_pixelmanager'] = []
            self.loose(name, at)
            self.exam.answer('pixelmanager', 1, name)
            kinds, result = self.kinds()
            self.assertEqual((kinds, result['plugins']['pixelmanager']['wrong_ad']), ({'google': 1}, 1), name)
        self.exam.files['landings'] = []
        self.loose('too old', START - timedelta(days=90, seconds=1))
        self.exam.files['answers_pixelmanager'] = []
        self.exam.answer('pixelmanager', 1, 'too old')
        self.assertEqual(self.kinds()[0], {'none': 1})

    def test_another_buyers_click_is_plainly_wrong(self):
        self.exam.google(1, at=START - timedelta(days=5))
        self.exam.google(2, ad=2)
        self.loose('G2')
        self.exam.files['clicks'].pop()
        self.exam.answer('prosper202', 1, 'G2')
        kinds, result = self.kinds()
        self.assertEqual((kinds, result['plugins']['prosper202']['wrong_ad'], result['plugins']['prosper202']['named_another_buyers_click']), ({'google': 1}, 1, 1))
        self.assertEqual(result['plugins']['pixelmanager']['named_another_buyers_click'], 0)
        self.assertIn('a click the log ties to another buyer', s.report(result))

    def test_a_click_google_knows_and_the_log_never_saw(self):
        self.exam.add('clicks', gclid='unseen', click_date='2027-02-20', campaign_id=1)
        self.exam.add('clicks', gclid='long ago', click_date='2026-11-29', campaign_id=1)
        for name, want in (('unseen', {'unknown': 1}), ('long ago', {'none': 1}), ('made up', {'none': 1})):
            self.exam.files['answers_pixelyoursite'] = []
            self.exam.answer('pixelyoursite', 1, name)
            self.assertEqual(self.kinds()[0], want, name)

    def test_a_plugin_that_keeps_only_tags_is_treated_alike_where_the_log_gives_no_ad(self):
        self.loose('lost', campaign='Spring+Sale', content='b1')
        tags = dict(platform='google', source='google', medium='cpc', campaign='spring sale')
        self.exam.answer('pixelyoursite', 1, content='b2', **tags)
        self.assertEqual(self.kinds()[0], {'none': 1})
        self.exam.answer('pixelyoursite', 1, content='b1', **tags)
        self.assertEqual(self.kinds()[0], {'unknown': 1})
        # But many people come from one ad, so tags alone never set aside an ad the log does give.
        self.exam.google(1, at=START - timedelta(days=5))
        self.assertEqual(self.kinds()[0], {'google': 1})

    def test_doubt_never_wins_and_never_hides_a_loss(self):
        """300 orders with a known ad. Prosper202 names a later click, tied to nobody, where it would have been wrong."""
        def store(wrong, loose):
            self.exam = Exam()
            for n in range(1, 301):
                at = START + timedelta(days=14) * (n - 1) / 299
                self.exam.order(n, at=at, refunded='1.00' if n < 7 else '0.00')
                gclid = self.exam.google(n, at=at - timedelta(days=1))
                self.exam.answer('prosper202', n, gclid if n > wrong else 'lost%d' % n)
                if n <= wrong and loose:
                    self.loose('lost%d' % n, at - timedelta(hours=1))
                if n % 2 or n <= wrong:
                    self.exam.answer('pixelyoursite', n, gclid)
                    self.exam.answer('pixelmanager', n, gclid)
            for n in range(1, 7):
                self.exam.order(9000 + n, buyer=n + 50, at=START, is_renewal='yes', original_order_id=n + 50)
            result = self.score()
            return [p['verdict'] for p in result['verdict']['parts'].values()], result

        self.assertEqual(store(20, False)[0], ['PASS', 'PASS', 'FAIL', 'PASS'])
        said, result = store(20, True)
        self.assertEqual(result['plugins']['prosper202']['share'], 1.0)
        self.assertEqual(result['in_doubt']['by_the_log_alone']['plugins']['prosper202']['wrong_ad'], 20)
        self.assertEqual(said, ['PASS', 'PASS', 'NOT ENOUGH DATA', 'PASS'])
        self.assertEqual(result['verdict']['overall'], 'NOT ENOUGH DATA')
        self.assertIn('hangs on 20 orders in doubt', s.report(result))
        self.assertIn("With the log's word taken for those: Prosper202 93.3%", s.report(result))
        self.assertEqual(store(10, True)[1]['verdict']['overall'], 'PASS')


class Consent(Case):
    def test_silence_is_no_consent_and_is_counted_apart_from_a_refusal(self):
        for n, consent in ((1, 'refused'), (2, 'unanswered'), (3, 'granted'), (4, 'unanswered')):
            self.exam.order(n, consent=consent, buyer=3 if n == 4 else n)
            self.exam.google(n, buyer=3 if n == 4 else n, at=START - timedelta(hours=9 - n))
        for plugin in ('pixelyoursite', 'prosper202'):
            for n in range(1, 5):
                self.exam.answer(plugin, n, 'G%d' % n)
        result = self.score()
        self.assertEqual({k: n for k, n in result['truth'].items() if n}, {'google': 1, 'refused': 1, 'unanswered': 2})
        for plugin in ('pixelyoursite', 'prosper202'):
            p = result['plugins'][plugin]
            self.assertEqual((p['judged'], p['named_an_ad_after_refusal'], p['named_an_ad_without_an_answer'], p['and_the_buyer_said_yes_elsewhere']), (1, 1, 2, 1))
        for words in ('1 refused consent, 2 never answered the banner', 'on 1 of these the buyer had said yes with another order'):
            self.assertIn(words, s.report(result))


class Ranges(unittest.TestCase):
    def test_wilson_against_newcombes_published_figure(self):
        low, high = s.share_range(15, 148)
        self.assertAlmostEqual(low, 0.0624, 4)
        self.assertAlmostEqual(high, 0.1605, 4)

    def test_the_paired_range_ends_where_the_score_test_says(self):
        """The same ends found the long way: the likelihood maximised by search, not by formula."""
        def z(b, c, n, delta):
            def likelihood(q):
                chances = (q + delta, q, 1 - 2 * q - delta)
                return sum(k * math.log(p) for k, p in zip((b, c, n - b - c), chances) if k) if min(chances) > 0 else -math.inf
            low, high = max(0.0, -delta), (1 - delta) / 2
            for _ in range(200):
                one, two = low + (high - low) / 3, high - (high - low) / 3
                low, high = (one, high) if likelihood(one) < likelihood(two) else (low, two)
            return (b - c - n * delta) / math.sqrt(n * (2 * low + delta * (1 - delta)))

        for b, c, n in ((12, 2, 44), (1, 1, 30), (30, 10, 200), (3, 9, 60)):
            low, high = s.paired_range(b, c, n)
            self.assertAlmostEqual(z(b, c, n, low), s.Z95, 3)
            self.assertAlmostEqual(z(b, c, n, high), -s.Z95, 3)

    def test_it_mirrors_and_contains_the_point(self):
        for b, c, n in ((0, 0, 1), (1, 0, 1), (5, 0, 5), (0, 9, 9), (3, 7, 50), (40, 40, 80), (1, 0, 10000)):
            low, high = s.paired_range(b, c, n)
            self.assertLessEqual(low, (b - c) / n + 1e-9)
            self.assertGreaterEqual(high, (b - c) / n - 1e-9)
            self.assertTrue(-1 <= low < high <= 1, (b, c, n, low, high))
            mirrored = s.paired_range(c, b, n)
            self.assertAlmostEqual(low, -mirrored[1], 6)
            self.assertAlmostEqual(high, -mirrored[0], 6)

    def test_nothing_to_nothing_is_not_certainty(self):
        self.assertEqual(s.paired_range(0, 0, 0), (-1.0, 1.0))
        low, high = s.paired_range(0, 0, 20)
        self.assertLess(low, -0.1)
        self.assertGreater(high, 0.1)
        self.assertLess(s.paired_range(3, 0, 3)[0], 0.5)

    def test_one_buyers_hundred_orders_say_little(self):
        values, one = [1] * 100, ['a'] * 100
        self.assertEqual(s.design_effect(values, one), 100)
        self.assertEqual(s.design_effect(values, list(range(100))), 1)
        self.assertLess(s.paired_range(100, 0, 100, 100)[0], 0.0)
        self.assertEqual(s.design_effect([], []), 1.0)

    def test_the_range_holds_the_truth_about_95_times_in_100(self):
        dice, held, runs = random.Random(7), 0, 600
        for _ in range(runs):
            values, buyers = [], []
            for who_ in range(150):
                ours, theirs = dice.random() < 0.94, dice.random() < 0.80
                for _ in range(dice.choice((1, 1, 1, 2, 4))):
                    # Three orders in four repeat what happened to the buyer's first.
                    if dice.random() > 0.75:
                        ours, theirs = dice.random() < 0.94, dice.random() < 0.80
                    values.append(int(ours) - int(theirs))
                    buyers.append(who_)
            low, high = s.paired_range(values.count(1), values.count(-1), len(values), s.design_effect(values, buyers))
            held += low <= 0.14 <= high
        self.assertGreater(held / runs, 0.92)

    def test_the_sample_size_gives_the_power_it_promises(self):
        dice, lead, differing = random.Random(11), 0.05, 0.25
        n = s.orders_needed(differing, lead)
        found, runs = 0, 400
        for _ in range(runs):
            draws = [dice.random() for _ in range(n)]
            b = sum(1 for d in draws if d < (differing + lead) / 2)
            c = sum(1 for d in draws if d > 1 - (differing - lead) / 2)
            found += s.paired_range(b, c, n)[0] > 0
        self.assertTrue(0.72 < found / runs < 0.90, found / runs)


class Verdicts(Case):
    def store(self, orders, ours, theirs, refunds=6, renewals=6, days=14):
        for n in range(1, orders + 1):
            at = START + timedelta(days=days) * ((n - 1) / max(1, orders - 1))
            self.exam.order(n, at=at, refunded='1.00' if n <= refunds else '0.00')
            gclid = self.exam.google(n, at=at - timedelta(hours=2))
            if n <= ours * orders:
                self.exam.answer('prosper202', n, gclid)
            if n > orders - theirs * orders:
                self.exam.answer('pixelyoursite', n, gclid)
                self.exam.answer('pixelmanager', n, gclid)
        for n in range(1, renewals + 1):
            self.exam.order(9000 + n, buyer=n, at=START, is_renewal='yes', original_order_id=n)
        return self.score()['verdict']

    def parts(self, verdict):
        return [p['verdict'] for p in verdict['parts'].values()]

    def test_pass(self):
        self.assertEqual(self.store(300, 0.97, 0.6)['overall'], 'PASS')

    def test_a_loss_and_a_low_share_fail(self):
        verdict = self.store(300, 0.6, 0.97)
        self.assertEqual(self.parts(verdict), ['FAIL', 'FAIL', 'FAIL', 'PASS'])
        self.assertEqual(verdict['overall'], 'FAIL')

    def test_ahead_but_under_95_fails(self):
        self.assertEqual(self.parts(self.store(400, 0.94, 0.5)), ['PASS', 'PASS', 'FAIL', 'PASS'])

    def test_few_orders_or_few_days_are_not_a_pass(self):
        self.assertEqual(self.parts(self.store(150, 1, 0)), ['NOT ENOUGH DATA'] * 3 + ['PASS'])
        self.exam = Exam()
        self.assertEqual(self.parts(self.store(300, 1, 0, days=5)), ['NOT ENOUGH DATA'] * 3 + ['PASS'])

    def test_no_refunds_or_renewals_is_not_a_pass(self):
        for refunds, renewals in ((0, 6), (6, 0)):
            self.exam = Exam()
            self.assertEqual(self.store(300, 1, 0.5, refunds, renewals)['overall'], 'NOT ENOUGH DATA')

    def test_a_tie_in_a_big_enough_store_fails(self):
        verdict = self.store(400, 1, 1)
        self.assertEqual(self.parts(verdict)[:2], ['FAIL', 'FAIL'])

    def test_one_wrong_cent_fails(self):
        self.store(300, 1, 0.5)
        self.exam.files['money_prosper202'][0]['net'] = '8.99'
        self.assertEqual(self.score()['verdict']['overall'], 'FAIL')

    def test_an_empty_store(self):
        result = self.score()
        self.assertEqual(result['verdict']['overall'], 'NOT ENOUGH DATA')
        self.assertIn('NOT ENOUGH DATA', s.report(result))
        self.assertEqual(result['against']['pixelmanager']['range'], (-1.0, 1.0))

    def test_the_command_end_to_end(self):
        self.store(300, 0.97, 0.6)
        dice = random.Random(1)
        for arm, extra in (('none', 0), ('prosper202', 20), ('pixelmanager', 5)):
            for n in range(40 if arm != 'pixelmanager' else 5):
                self.exam.add('timings', sample_id='%s%d' % (arm, n), arm=arm, step='place_order', ms='%.3f' % (500 + extra + dice.random() * 30))
        for plugin, got in (('prosper202', 'runs'), ('pixelyoursite', 'fails')):
            self.exam.add('hosts', host='h', php='7.4', database='mysql 8.0', wordpress='7.2', woocommerce='11.4.2', order_storage='posts', plugin=plugin, result=got)
        self.exam.write(self.dir)
        out, path = io.StringIO(), os.path.join(self.dir, 'out.json')
        with contextlib.redirect_stdout(out):
            self.assertEqual(s.main([self.dir, '--json', path, '--generated']), 0)
        text = out.getvalue()
        for words in ('GENERATED ORDERS', 'PASS (on generated orders)', 'adds +', 'too few samples', 'runs on 1 of 1', 'runs on 0 of 1'):
            self.assertIn(words, text)
        self.assertTrue(os.path.getsize(path) > 1000)
        with contextlib.redirect_stdout(io.StringIO()) as plain:
            s.main([self.dir])
        self.assertNotIn('GENERATED', plain.getvalue())


if __name__ == '__main__':
    unittest.main()
