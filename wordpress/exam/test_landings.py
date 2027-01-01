"""python3 -m unittest test_landings (from this directory)"""
import contextlib
import csv
import gzip
import io
import json
import os
import shutil
import subprocess
import tempfile
import unittest

import landings as l
import score as s

ANN, BOB = 'a' * 64, 'b' * 64


def line(ip, at, target, referrer='-', agent='Firefox', status=200, method='GET', visitor=None):
    return '%s - - [%s +0200] "%s %s HTTP/1.1" %d 512 "%s" "%s"%s\n' % (ip, at, method, target, status, referrer, agent, '' if visitor is None else ' "%s"' % visitor)


class WhatIsAnAd(unittest.TestCase):
    def test_addresses(self):
        for query, want in (
            ('gclid=G1', ('google', 'gclid', 'G1', 'yes')),
            ('gbraid=B&gclid=G&gad_campaignid=7', ('google', 'gclid', 'G', 'yes')),
            ('gad_source=1&gad_campaignid=7', ('google', '', '', 'yes')),
            ('gad_source=1', ('google', '', '', 'unknown')),
            ('gclid=stale&x=1&gclid=real', ('google', 'gclid', 'real', 'yes')),
            ('fbclid=F', ('meta', 'fbclid', 'F', 'unknown')),
            ('fbclid=F&utm_source=ig&utm_medium=paid_social', ('meta', 'fbclid', 'F', 'yes')),
            ('fbclid=F&adset_id=5&ad_id=6', ('meta', 'fbclid', 'F', 'yes')),
            ('epik=E&pp=0', ('pinterest', 'epik', 'E', 'yes')),
            ('epik=E&pp=1', ('pinterest', 'epik', 'E', 'unknown')),
            ('ScCid=S', ('snapchat', 'sccid', 'S', 'yes')),
            # The last one that was filled in.
            ('gclid=real&gclid=', ('google', 'gclid', 'real', 'yes')),
            ('gclid=real&gclid={gclid}', ('google', 'gclid', 'real', 'yes')),
            ('ttclid=real&ttclid=__CLICKID__', ('tiktok', 'ttclid', 'real', 'yes')),
            ('GCLID=first&gclid=last', ('google', 'gclid', 'last', 'yes')),
            ('gclid=first&GCLID=last', ('google', 'gclid', 'last', 'yes')),
            ('utm_source=google&utm_medium=cpc&utm_medium={placement}', ('google', '', '', 'yes')),
            ('tblci=T', ('other', 'other', 'T', 'yes')),
            ('utm_source=bing&utm_medium=cpc', ('microsoft', '', '', 'yes')),
            ('utm_source=partner.example&utm_medium=Paid-Search', ('other', '', '', 'yes')),
            ('utm_source=news&utm_medium=email', None), ('utm_source=google&utm_medium=organic', None), ('utm_medium=cpc', None),
            ('utm_source=x&utm_medium=seminar', None), ('srsltid=free-listing', None), ('gclid=', None), ('', None),
        ):
            row = l.landing('/shop/?' + query + '#top')
            self.assertEqual(row and tuple(row[c] for c in ('platform', 'click_id_type', 'click_id', 'is_ad')), want, query)

    def test_numbers_and_words_come_through_whole(self):
        row = l.landing('/?gclid=G&utm_campaign=%C3%89t%C3%A9+50%25+%7C+a%3Db&campaignid=11&adgroupid=22&creative=33&utm_term=%0Ax')
        self.assertEqual((row['campaign'], row['campaign_id'], row['ad_group_id'], row['ad_id'], row['term']), ('Été 50% | a=b', '11', '22', '33', 'x'))


    @unittest.skipUnless(shutil.which('node'), 'needs Node')
    def test_the_analytics_query_reads_an_address_the_same_way(self):
        with open(os.path.join(os.path.dirname(os.path.abspath(__file__)), 'ga4-answers.sql'), encoding='utf-8') as handle:
            body = handle.read().split('LANGUAGE js AS r"""')[1].split('""";')[0]
        queries = ('gclid=a&gclid=b', 'gclid=a&gclid=', 'gclid=a&gclid=%20', 'gclid=a&gclid={gclid}', 'gclid=a&gclid={{x y}}', 'ttclid=a&ttclid=__CLICKID__', 'GCLID=a&gclid=b', 'gclid=b&GCLID=a', 'ScCid=S',
                   'gclid=g&utm_source=google&utm_source=bing&utm_medium=cpc&utm_campaign=1&utm_campaign=2&utm_content=x&utm_content={creative}',
                   'utm_source=tiktok&utm_medium=paid&utm_campaign=17&utm_content=__CID__', 'utm_source=news&utm_medium=email', 'utm_medium=cpc', 'tblci=T&fbclid=F', 'yclid=Y', 'msclkid=m&gclid=g', 'utm_source=a+b&utm_medium=Paid%20Search', '')
        done = subprocess.run(['node', '-e', 'const ad = new Function("page", process.argv[1]); console.log(JSON.stringify(JSON.parse(process.argv[2]).map(q => ad("https://shop.example/?" + q + "#top"))));', body, json.dumps(queries)],
                              capture_output=True, text=True, check=True)
        for query, theirs in zip(queries, json.loads(done.stdout)):
            ours = l.landing('/?' + query)
            self.assertEqual(theirs, ours and {c: ours[c] for c in ('click_id_type', 'click_id', 'source', 'medium', 'campaign', 'content', 'term')}, query)


class WhoseLandingItIs(unittest.TestCase):
    def setUp(self):
        self.dir = tempfile.mkdtemp()
        self.addCleanup(shutil.rmtree, self.dir)

    def run_it(self, orders, *logs, since=''):
        private, out = os.path.join(self.dir, 'private.csv'), os.path.join(self.dir, 'landings.csv')
        with open(private, 'w', newline='') as handle:
            csv.writer(handle).writerows([l.PRIVATE] + orders)
        paths = []
        for n, text in enumerate(logs):
            paths.append(os.path.join(self.dir, 'log%d%s' % (n, '.gz' if n else '')))
            with (gzip.open if n else open)(paths[-1], 'wt', encoding='utf-8') as handle:
                handle.write(text)
        self.errors = io.StringIO()
        self.said = io.StringIO()
        with contextlib.redirect_stdout(self.said), contextlib.redirect_stderr(self.errors):
            self.status = l.main(['--orders', private, '--host', 'shop.example', '--out', out, '--since', since] + paths)
        return s.read_landings(out) if self.status == 0 else None

    def test_by_address_and_browser_over_days_and_files(self):
        rows = self.run_it([['5', ANN, '2027-03-03T10:00:00Z', '1.1.1.1', 'Firefox']],
                           line('1.1.1.1', '03/Mar/2027:11:59:00', '/?gclid=G2') + line('9.9.9.9', '03/Mar/2027:11:59:00', '/?gclid=G3'),
                           line('1.1.1.1', '01/Mar/2027:00:30:00', '/?gclid=G1'))
        self.assertEqual([(r['click_id'], r['landed_at'], r['buyer']) for r in rows],
                         [('G1', '2027-02-28T22:30:00Z', ANN), ('G2', '2027-03-03T09:59:00Z', ANN), ('G3', '2027-03-03T09:59:00Z', '')])

    def test_two_buyers_behind_one_address_prove_nothing(self):
        orders = [['5', ANN, '2027-03-03T10:00:00Z', '1.1.1.1', 'Firefox'], ['6', BOB, '2027-03-03T10:05:00Z', '1.1.1.1', 'Firefox']]
        rows = self.run_it(orders, line('1.1.1.1', '03/Mar/2027:11:00:00', '/?gclid=G1'))
        self.assertEqual([(r['buyer'], r['is_ad']) for r in rows], [(ANN, 'unknown'), (BOB, 'unknown')])

    def test_the_servers_visitor_number_tells_them_apart_and_outlives_the_address(self):
        orders = [['5', ANN, '2027-03-03T10:00:00Z', '1.1.1.1', 'Firefox'], ['6', BOB, '2027-03-03T10:05:00Z', '1.1.1.1', 'Firefox']]
        rows = self.run_it(orders, line('7.7.7.7', '01/Mar/2027:11:00:00', '/?gclid=G1', visitor='v1')
                           + line('1.1.1.1', '03/Mar/2027:12:00:30', '/checkout/order-received/5/?key=k', visitor='v1')
                           + line('1.1.1.1', '03/Mar/2027:12:05:30', '/checkout/order-received/6/?key=k', visitor='v2')
                           + line('3.3.3.3', '20/Mar/2027:12:05:30', '/checkout/order-received/5/?key=k', visitor='v3')
                           + line('3.3.3.3', '01/Mar/2027:12:05:30', '/?gclid=G9', visitor='v3'))
        self.assertEqual([(r['click_id'], r['buyer'], r['is_ad']) for r in rows], [('G1', ANN, 'yes'), ('G9', '', 'yes')])

    def test_the_number_as_nginx_writes_it(self):
        # It logs "$uid_got$uid_set": "-name=x" on the visit that gets the number, "name=x-" on the next.
        rows = self.run_it([['5', ANN, '2027-03-03T10:00:00Z', '1.1.1.1', 'Firefox']],
                           line('7.7.7.7', '01/Mar/2027:11:00:00', '/?gclid=G1', visitor='-examid=100012ACBAEC376B1400421402030303')
                           + line('1.1.1.1', '03/Mar/2027:12:00:30', '/checkout/order-received/5/', visitor='examid=100012ACBAEC376B1400421402030303-')
                           + line('7.7.7.8', '01/Mar/2027:11:00:00', '/?gclid=G2', visitor='--'))
        self.assertEqual([(r['click_id'], r['buyer'], r['is_ad']) for r in rows], [('G1', ANN, 'yes'), ('G2', '', 'yes')])

    def test_a_number_given_only_after_the_banners_yes(self):
        orders = [['5', ANN, '2027-03-03T10:00:00Z', '1.1.1.1', 'Firefox']]
        bought = line('1.1.1.1', '03/Mar/2027:12:00:30', '/checkout/order-received/5/', visitor='v1')
        ad = line('7.7.7.7', '01/Mar/2027:11:00:00', '/?gclid=G1', visitor='-')
        for more, buyer in ((line('7.7.7.7', '01/Mar/2027:11:30:00', '/shop/', visitor='v1'), ANN), (line('7.7.7.7', '01/Mar/2027:11:30:01', '/shop/', visitor='v1'), ''),
                            (line('7.7.7.7', '01/Mar/2027:10:59:59', '/shop/', visitor='v1'), ''), (line('7.7.7.7', '01/Mar/2027:11:05:00', '/shop/', agent='Safari', visitor='v1'), ''),
                            (line('7.7.7.7', '01/Mar/2027:11:05:00', '/shop/', visitor='v1') + line('7.7.7.7', '01/Mar/2027:11:06:00', '/shop/', visitor='v2'), '')):
            self.assertEqual([(r['buyer'], r['is_ad']) for r in self.run_it(orders, ad + more + bought)], [(buyer, 'yes')], more)

    def test_a_number_out_of_a_cache_is_not_used(self):
        orders = [['5', ANN, '2027-03-03T10:00:00Z', '1.1.1.1', 'Firefox']]
        log = line('7.7.7.7', '01/Mar/2027:11:00:00', '/?gclid=G1', agent='Safari', visitor='same') + line('1.1.1.1', '03/Mar/2027:12:00:30', '/checkout/order-received/5/', visitor='same')
        others = ''.join(line('9.9.9.%d' % n, '01/Mar/2027:12:00:00', '/shop/', agent='Browser %d' % n, visitor='same') for n in range(2))
        self.assertEqual([r['buyer'] for r in self.run_it(orders, log)], [ANN])
        self.assertEqual([r['buyer'] for r in self.run_it(orders, log + others)], [''])
        self.assertIn('1 visitor numbers went to several browsers', self.said.getvalue())

    def test_an_ipv6_address_changes_its_second_half_every_day(self):
        orders = [['5', ANN, '2027-03-03T10:00:00Z', '2001:db8:1:2:aaaa::1', 'Firefox'], ['6', BOB, '2027-03-03T10:00:00Z', '4.4.4.4', 'Firefox']]
        rows = self.run_it(orders, ''.join(line(ip, '01/Mar/2027:11:00:0%d' % n, '/?gclid=G%d' % n) for n, ip in enumerate(('2001:db8:1:2:bbbb:cc::9', '2001:db8:1:3:aaaa::1', '::ffff:4.4.4.4'))))
        self.assertEqual([r['buyer'] for r in rows], [ANN, '', BOB])

    def test_it_says_when_the_log_knows_few_of_the_buyers(self):
        orders = [['5', ANN, '2027-03-03T10:00:00Z', '1.1.1.1', 'Firefox'], ['6', BOB, '2027-03-03T10:05:00Z', '2.2.2.2', 'Firefox'], ['7', BOB, '2027-03-04T10:05:00Z', '2.2.2.2', 'Firefox'],
                  ['4', BOB, '2026-03-03T10:05:00Z', '2.2.2.2', 'Firefox'], ['8', BOB, '2027-03-05T10:05:00Z', '', '']]
        self.run_it(orders, line('1.1.1.1', '03/Mar/2027:11:00:00', '/'))
        self.assertIn('the buyer of 1 of the 3 orders placed since it began. That is few', self.said.getvalue())
        self.run_it(orders, line('1.1.1.1', '03/Mar/2027:11:00:00', '/') + line('2.2.2.2', '03/Mar/2027:11:00:00', '/'))
        self.assertIn('the buyer of 3 of the 3 orders placed since it began.\n', self.said.getvalue())

    def test_another_number_at_the_same_address_is_not_proven(self):
        rows = self.run_it([['5', ANN, '2027-03-03T10:00:00Z', '1.1.1.1', 'Firefox']],
                           line('1.1.1.1', '03/Mar/2027:11:00:00', '/?gclid=G1', visitor='v9') + line('1.1.1.1', '03/Mar/2027:12:00:30', '/checkout/order-received/5/', visitor='v1'))
        self.assertEqual([(r['buyer'], r['is_ad']) for r in rows], [(ANN, 'unknown')])

    def test_landings_before_the_plugins_were_on_are_left_out(self):
        log = line('1.1.1.1', '02/Mar/2027:11:00:00', '/?gclid=G1') + line('1.1.1.1', '03/Mar/2027:11:00:00', '/?gclid=G2')
        self.assertEqual([r['click_id'] for r in self.run_it([], log, since='2027-03-03T00:00:00Z')], ['G2'])
        self.assertIsNone(self.run_it([], log, since='yesterday'))

    def test_what_is_not_a_landing(self):
        rows = self.run_it([], line('1.1.1.1', '03/Mar/2027:11:00:00', '/?gclid=A', referrer='https://shop.example/product/')
                           + line('1.1.1.1', '03/Mar/2027:11:00:00', '/?gclid=B', status=404) + line('1.1.1.1', '03/Mar/2027:11:00:00', '/?gclid=C', method='POST')
                           + line('1.1.1.1', '03/Mar/2027:11:00:00', '/?gclid=D', status=301, referrer='https://www.google.com/'))
        self.assertEqual([r['click_id'] for r in rows], ['D'])

    def test_a_line_it_cannot_read_stops_it(self):
        self.assertIsNone(self.run_it([], line('1.1.1.1', '03/Mar/2027:11:00:00', '/') + 'nonsense\n'))
        self.assertIn('line 2', self.errors.getvalue())
        self.assertIsNone(self.run_it([['5', 'ann@example.test', '2027-03-03T10:00:00Z', '1.1.1.1', 'x']], ''))
        self.assertIn('line 2', self.errors.getvalue())


if __name__ == '__main__':
    unittest.main()
