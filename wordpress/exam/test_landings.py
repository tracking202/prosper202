"""python3 -m unittest test_landings (from this directory)"""
import contextlib
import csv
import gzip
import io
import os
import shutil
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
        with contextlib.redirect_stdout(io.StringIO()), contextlib.redirect_stderr(self.errors):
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
