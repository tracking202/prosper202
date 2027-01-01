"""python3 -m unittest test_split (from this directory)"""
import contextlib
import io
import os
import shutil
import tempfile
import unittest
from datetime import timedelta

import score
import split
from test_score import START, Exam, stamp, who


class Split(unittest.TestCase):
    def setUp(self):
        self.dir = tempfile.mkdtemp()
        self.addCleanup(shutil.rmtree, self.dir)
        self.exam = Exam()
        self.start = START - timedelta(hours=1)

    def at(self, name):
        return os.path.join(self.dir, name)

    def run_it(self, *arguments):
        self.errors = io.StringIO()
        with contextlib.redirect_stdout(io.StringIO()), contextlib.redirect_stderr(self.errors):
            return split.main([arguments[0]] + [a if a.startswith('--') or a.isdigit() or a.endswith('Z') else self.at(a) for a in arguments[1:]])

    def store(self, days=30):
        # One order a day, each by its own buyer; the first two buyers come back in the last week.
        for n in range(days + 1):
            at = START + timedelta(days=n)
            self.exam.order(n + 1, buyer={days: 1, days - 1: 2}.get(n, n + 1), at=at)
            self.exam.google(n + 1, buyer=n + 1, at=at - timedelta(minutes=5))
            self.exam.answer('prosper202', n + 1, 'G%d' % (n + 1))
        os.makedirs(self.at('whole'))
        self.exam.write(self.at('whole'))

    def seal(self, *more):
        return self.run_it('seal', 'whole', '--start', stamp(self.start), '--tuning', 'tuning', '--sealed', 'r.zip', '--seal', 'r.sha256', *more)

    def test_no_buyer_and_no_order_in_both_parts(self):
        self.store()
        self.assertEqual(self.seal(), 0)
        self.assertEqual(self.run_it('open', 'r.zip', '--seal', 'r.sha256', '--to', 'final'), 0)
        tuning, final = score.Data(self.at('tuning')), score.Data(self.at('final'))
        buyers = [{o['buyer'] for o in d.orders.values()} for d in (tuning, final)]
        self.assertFalse(buyers[0] & buyers[1])
        self.assertFalse(buyers[0] & {l['buyer'] for l in final.landings})
        self.assertFalse(buyers[1] & {l['buyer'] for l in tuning.landings})
        self.assertIn(who(1), buyers[1])
        self.assertEqual((len(tuning.orders), len(final.orders)), (14, 15))
        self.assertTrue(all(o.at >= START + timedelta(days=16) for o in final.orders.values()))
        # A returning buyer's first click is with his last order, so the order can still be judged.
        self.assertIn('L1-G1', {l['landing_id'] for l in final.landings})
        self.assertIn('G1', final.clicks)
        self.assertEqual(set(final.money['prosper202']), set(final.orders))

    def test_it_opens_once_and_only_as_sealed(self):
        self.store()
        self.seal()
        self.assertEqual(self.seal(), 2)
        with open(self.at('r.zip'), 'ab') as handle:
            handle.write(b'x')
        self.assertEqual(self.run_it('open', 'r.zip', '--seal', 'r.sha256', '--to', 'final'), 2)
        self.assertIn('not the file that was sealed', self.errors.getvalue())
        with open(self.at('r.zip'), 'rb+') as handle:
            handle.truncate(os.path.getsize(self.at('r.zip')) - 1)
        self.assertEqual(self.run_it('open', 'r.zip', '--seal', 'r.sha256', '--to', 'final'), 0)
        self.assertEqual(self.run_it('open', 'r.zip', '--seal', 'r.sha256', '--to', 'again'), 2)
        self.assertIn('opened before', self.errors.getvalue())

    def test_too_short_a_test_is_refused(self):
        self.store(27)
        self.assertEqual(self.seal(), 2)
        self.assertIn('at least 28', self.errors.getvalue())

    def test_orders_from_before_the_start_are_in_neither_part_and_make_no_test_longer(self):
        self.store(40)
        self.start = START + timedelta(days=13)
        self.assertEqual(self.seal(), 2)
        self.assertIn('at least 28', self.errors.getvalue())
        self.start = START + timedelta(days=12)
        self.exam.google(20, buyer=20, at=self.start - timedelta(seconds=1), click_id='before')
        self.exam.google(20, buyer=20, at=self.start, click_id='on time')
        self.exam.write(self.at('whole'))
        self.assertEqual(self.seal(), 0)
        self.run_it('open', 'r.zip', '--seal', 'r.sha256', '--to', 'final')
        tuning, final = score.Data(self.at('tuning')), score.Data(self.at('final'))
        self.assertEqual(min(o.at for o in tuning.orders.values()), self.start)
        self.assertEqual([l['click_id'] for l in tuning.landings + final.landings if l['buyer'] == who(20)], ['G20', 'on time'])
        with open(self.at('r.sha256'), encoding='utf-8') as handle:
            self.assertIn('The test began %s.' % stamp(self.start), handle.readline())
        self.assertEqual(set(tuning.money['prosper202']), set(tuning.orders))
        self.assertEqual((len(tuning.orders), len(final.orders)), (14, 15))

    def test_what_a_reserved_order_names_is_there_to_judge_it_by(self):
        # Order 20 names a click the log ties to nobody, 21 one it ties to buyer 5: in doubt, and plainly wrong.
        for number, click in ((20, 'loose'), (21, 'G5')):
            self.exam.files['answers_pixelmanager'].append(dict(dict.fromkeys(score.HEADERS['answers'].split(','), ''), order_id=str(number), platform='google', click_id_type='gclid', click_id=click))
        self.exam.add('answers_woocommerce', order_id=22, platform='other', source='news', medium='cpc', campaign='Spring+sale', content='b1')
        loose = dict(buyer='', is_ad='yes', landed_at=stamp(START + timedelta(days=3)))
        self.exam.add('landings', landing_id='x1', platform='google', click_id_type='gclid', click_id='loose', **loose)
        self.exam.add('landings', landing_id='x2', platform='google', click_id_type='gclid', click_id='nobody', **loose)
        self.exam.add('landings', landing_id='x3', platform='other', source='news', medium='cpc', campaign='spring sale', content='b1', **loose)
        self.store()
        self.assertEqual(self.seal(), 0)
        self.run_it('open', 'r.zip', '--seal', 'r.sha256', '--to', 'final')
        tuning, final = ({l['landing_id'] for l in score.Data(self.at(d)).landings} for d in ('tuning', 'final'))
        self.assertEqual({'x1', 'x3', 'L5-G5'} - final, set())
        self.assertNotIn('x2', final)
        self.assertEqual({'x1', 'x2', 'x3', 'L5-G5'} - tuning, set())
        self.assertEqual(score.score(score.Data(self.at('final')))['plugins']['pixelmanager']['named_another_buyers_click'], 1)

    def test_the_seal_names_every_script_that_made_the_files(self):
        self.store()
        self.seal()
        with open(self.at('r.sha256'), encoding='utf-8') as handle:
            named = dict(reversed(line.split()) for line in handle if not line.startswith('#'))
        for script in ('score.py', 'landings.py', 'split.py', 'export-store.php', 'exam-recorder.php', 'ga4-answers.sql'):
            self.assertEqual(named.get(script), split.sha256(os.path.join(split.HERE, script)), script)

    def test_a_small_store_reserves_more_days(self):
        self.store(50)
        self.assertEqual(self.seal('--days', '13'), 2)
        self.assertEqual(self.seal('--days', '40'), 2)
        self.assertEqual(self.seal('--days', '30'), 0)
        self.assertEqual(len(score.Data(self.at('tuning')).orders), 18)

    def test_an_email_anywhere_stops_it(self):
        self.store()
        self.exam.files['answers_prosper202'][3]['term'] = 'ann@example.test'
        self.exam.write(self.at('whole'))
        self.assertEqual(self.seal(), 2)
        self.assertIn('email', self.errors.getvalue())
        self.assertFalse(os.path.exists(self.at('r.zip')))

    def test_a_row_for_an_order_the_store_does_not_have_reaches_the_final_score(self):
        self.store()
        self.exam.add('money_prosper202', order_id=999, kind='order', currency='USD', decimals=2, gross='1.00', refunded='0.00', net='1.00')
        self.exam.write(self.at('whole'))
        self.seal()
        self.run_it('open', 'r.zip', '--seal', 'r.sha256', '--to', 'final')
        self.assertIn('order 999', ' '.join(score.score(score.Data(self.at('final')))['plugins']['prosper202']['money']['errors']))


if __name__ == '__main__':
    unittest.main()
