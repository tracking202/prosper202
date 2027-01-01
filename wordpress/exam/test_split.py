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
from test_score import START, Exam, who


class Split(unittest.TestCase):
    def setUp(self):
        self.dir = tempfile.mkdtemp()
        self.addCleanup(shutil.rmtree, self.dir)
        self.exam = Exam()

    def at(self, name):
        return os.path.join(self.dir, name)

    def run_it(self, *arguments):
        self.errors = io.StringIO()
        with contextlib.redirect_stdout(io.StringIO()), contextlib.redirect_stderr(self.errors):
            return split.main([arguments[0]] + [a if a.startswith('--') or a.isdigit() else self.at(a) for a in arguments[1:]])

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
        return self.run_it('seal', 'whole', '--tuning', 'tuning', '--sealed', 'r.zip', '--seal', 'r.sha256', *more)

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
