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

    def test_only_a_plugins_own_purchase_lets_it_answer(self):
        """Each rival's event also reaches the other's Meta pixel, and a page view is not a purchase."""
        meta, google, bing = 'https://www.facebook.com/tr/?id=900&ev=', 'https://www.google-analytics.com/g/collect?v=2&tid=G-X', 'https://bat.bing.com/action/0?ti=97&evt='
        cases = (('meta', meta + 'Purchase&eid=pmw_5', True), ('meta', meta + 'PageView', False), ('meta', meta + 'Purchase&cd%5Bplugin%5D=PixelYourSite', False),
                 ('meta', 'https://www.facebook.com/tr/?id=800&ev=Purchase&eid=pmw_5', False),
                 ('google', google + '&en=purchase', True), ('google', google, True), ('google', google + '&en=page_view', False), ('google', google + '&en=purchase&gcs=G100', False),
                 ('google', 'https://googleads.g.doubleclick.net/pagead/viewthroughconversion/123/?en=page_view', False), ('google', 'https://www.googleadservices.com/pagead/conversion/123/?label=a', True),
                 ('bing', bing + 'pageLoad', False), ('bing', bing + 'custom&ea=purchase', True), ('bing', 'https://bat.bing.com/p/action/97.js', False))
        code = """function get_option() { return array('google' => array('ads' => array('conversion_id' => '123'), 'analytics' => array('ga4' => array('measurement_id' => 'G-X'))), 'facebook' => array('pixel_id' => '900'), 'bing' => array('uet_tag_id' => '97')); }
        function wp_check_invalid_utf8($text) { return $text; }
        class Placed extends WC_Order { function get_id() { return 5; } } $out = array();
        foreach (json_decode(%r, true) as $url) { $page = array('requests' => array($url), 'cookies' => array('_gcl_aw' => 'GCL.1.g', '_fbc' => 'fb.1.2.f', '_uetmsclkid' => '_uetm'));
            $out[] = implode(' ', array_column(array_filter(exam_pixelmanager(new Placed(), array($page))), 'platform')); }
        echo json_encode($out);""" % json.dumps([c[1] for c in cases])
        platform = {'meta': 'meta', 'google': 'google', 'bing': 'microsoft'}
        self.assertEqual(self.php(code), [platform[kind] if wanted else '' for kind, _, wanted in cases])
        # PixelYourSite, the other way round.
        code = """$out = array(); foreach (array('&eid=pmw_5', '&cd%5Bplugin%5D=PixelYourSite') as $mark) { $out[] = exam_sent(array(array('requests' => array('https://www.facebook.com/tr/?id=800&ev=Purchase' . $mark))), 'facebook.com', array('800'), 'pixelmanager'); } echo json_encode($out);"""
        self.assertEqual(self.php(code), [False, True])

    def test_the_list_of_purchases_says_who_sent_each_and_how_often(self):
        sent = ['https://www.facebook.com/tr/?id=900&ev=Purchase&eid=pmw_5', 'https://www.facebook.com/tr/?id=800&ev=Purchase&eid=pmw_5', 'https://www.facebook.com/tr/?id=800&ev=Purchase&cd%5Bplugin%5D=PixelYourSite',
                'https://www.facebook.com/tr/?id=800&ev=PageView', 'https://www.google-analytics.com/g/collect?tid=G-X&en=purchase', 'https://www.google-analytics.com/g/collect?tid=G-X&en=purchase&x=2']
        code = "echo json_encode(exam_purchases(array(array('requests' => array_slice(%s, 0, 2)), array('requests' => %s))));" % ((('json_decode(%r, true)' % json.dumps(sent)),) * 2)
        self.assertEqual(self.php(code), {'www.facebook.com 800|pixelmanager': 1, 'www.facebook.com 800|pixelyoursite': 1, 'www.facebook.com 900|pixelmanager': 1, 'www.google-analytics.com G-X|': 2})

    def test_the_recorder_tells_silence_from_a_refusal(self):
        code = """define('ABSPATH', '/'); function add_action() {} function add_filter() {} function apply_filters($name, $value) { return $value; }
        $type = ''; function wp_get_consent_type() { global $type; return $type; } function wp_has_consent() { global $type; $said = $_COOKIE['wp_consent_marketing'] ?? ''; return $said === 'allow' || ($said === '' && $type === 'optout'); }
        require %r; $out = array();
        foreach (array('', 'optin', 'optout') as $type) { foreach (array(null, 'deny', 'allow') as $said) { $_COOKIE = $said === null ? array() : array('wp_consent_marketing' => $said); $out[$type][] = exam_recorder_consent(); } }
        echo json_encode($out);""" % os.path.join(HERE, 'exam-recorder.php')
        done = subprocess.run(['php', '-d', 'display_errors=stderr'], input='<?php ' + code, capture_output=True, text=True)
        self.assertEqual((done.returncode, done.stderr), (0, ''), done.stdout)
        self.assertEqual(json.loads(done.stdout), {'': ['not_asked'] * 3, 'optin': ['unanswered', 'refused', 'granted'], 'optout': ['granted', 'refused', 'granted']})

    def test_when_an_order_was_placed(self):
        code = """$made = '2027-03-01T10:00:00Z'; $out = array();
        foreach (array(array('checkout', array()), array('store-api', array()), array('admin', array()), array('checkout', array('2027-03-01T10:00:01Z', '2027-03-02T06:00:00Z')),
            array('store-api', array('2027-03-01T09:59:59Z'))) as list($via, $notes)) { $order = new WC_Order(); $order->via = $via; $out[] = exam_placed($order, $made, $notes); }
        echo json_encode($out);"""
        made = '2027-03-01T10:00:00Z'
        self.assertEqual(self.php(code), ['', '', made, '2027-03-02T06:00:00Z', made])


if __name__ == '__main__':
    unittest.main()
