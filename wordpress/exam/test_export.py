"""python3 -m unittest test_export (from this directory). Runs export-store.php's own functions in PHP, without a store."""
import json
import os
import shutil
import subprocess
import unittest

HERE = os.path.dirname(os.path.abspath(__file__))


@unittest.skipUnless(shutil.which('php'), 'needs PHP')
class Export(unittest.TestCase):
    def php(self, code):
        with open(os.path.join(HERE, 'export-store.php'), encoding='utf-8') as handle:
            source, last, _ = handle.read().rpartition('\nexam_export(')
        self.assertTrue(last)
        source = source.replace('<?php', "define('ABSPATH', '/'); class WC_Order { public $via; function get_created_via() { return $this->via; } }", 1)
        done = subprocess.run(['php', '-d', 'display_errors=stderr'], input='<?php ' + source + '\n' + code, capture_output=True, text=True)
        self.assertEqual((done.returncode, done.stderr), (0, ''), done.stdout)
        return json.loads(done.stdout)

    def originals(self, renews, at):
        code = 'echo json_encode(exam_originals(json_decode(%r, true), json_decode(%r, true)), JSON_FORCE_OBJECT);'
        return {int(k): v for k, v in self.php(code % (json.dumps(renews), json.dumps(at))).items()}

    def test_a_renewal_of_two_subscriptions_goes_back_to_the_earliest_first_order(self):
        at = {10: 500, 11: 300, 12: 300, 20: 900}
        for listed in ({'wcs1': 10, 'wcs2': 11}, {'wcs2': 11, 'wcs1': 10}, {'wcs1': 10, 'wcs3': 12, 'wcs2': 11}):
            self.assertEqual(self.originals({20: listed}, at), {20: 11}, listed)

    def test_when_the_first_order_is_gone(self):
        at = {20: 900, 21: 950, 22: 990}
        self.assertEqual(self.originals({20: {'wcs1': 0}, 21: {'wcs1': 5}, 22: {'wcs1': 0}}, at), {20: 0, 21: 20, 22: 20})

    def test_an_order_that_is_itself_a_renewal_is_never_the_first(self):
        at = {10: 100, 20: 900, 21: 950}
        self.assertEqual(self.originals({20: {'wcs1': 0, 'wcs2': 10}, 21: {'wcs1': 0}}, at), {20: 10, 21: 10})

    def test_when_an_order_was_placed(self):
        code = """$made = '2027-03-01T10:00:00Z'; $out = array();
        foreach (array(array('checkout', array()), array('store-api', array()), array('admin', array()), array('checkout', array('2027-03-01T10:00:01Z', '2027-03-02T06:00:00Z')),
            array('store-api', array('2027-03-01T09:59:59Z'))) as list($via, $notes)) { $order = new WC_Order(); $order->via = $via; $out[] = exam_placed($order, $made, $notes); }
        echo json_encode($out);"""
        made = '2027-03-01T10:00:00Z'
        self.assertEqual(self.php(code), ['', '', made, '2027-03-02T06:00:00Z', made])


if __name__ == '__main__':
    unittest.main()
