#!/usr/bin/env python3
"""Times the checkout of a COPY of the store with no tracking plugin, with each one alone, and with all three.

    python3 timings.py --store https://copy.example --wp "wp --path=/var/www/copy" --product 123 --out timings.csv

It switches plugins off and on and places real orders (cash on delivery, or --pay) for a product in stock, so never
point it at the live store. The arms take turns and change places every round, so a busy minute hits them all.
Standard library only. Writes timings.csv as FORMAT.md describes it.
"""
import argparse
import csv
import http.cookiejar
import json
import shlex
import subprocess
import sys
import time
import urllib.error
import urllib.request

PLUGINS = {
    'prosper202': 'prosper202-order-attribution', 'pixelyoursite': 'pixelyoursite',
    'pixelmanager': 'woocommerce-google-adwords-conversion-tracking-tag',
}
ARMS = ('none',) + tuple(PLUGINS) + ('all',)


class TimingError(Exception):
    pass


def switch(wp, arm):
    """Leaves exactly this arm's plugins on. One activation can undo another, so check and repeat."""
    wanted = {slug for name, slug in PLUGINS.items() if arm in (name, 'all')}
    for _ in range(3):
        listed = subprocess.run(wp + ['plugin', 'list', '--status=active', '--field=name'], capture_output=True, text=True)
        if listed.returncode:
            raise TimingError('wp plugin list failed: ' + listed.stderr.strip()[-300:])
        on = set(listed.stdout.split()) & set(PLUGINS.values())
        if on == wanted:
            return
        for action, slugs in (('deactivate', on - wanted), ('activate', wanted - on)):
            for slug in sorted(slugs):
                done = subprocess.run(wp + ['plugin', action, slug], capture_output=True, text=True)
                if done.returncode:
                    raise TimingError('wp plugin %s %s failed: %s' % (action, slug, done.stderr.strip()[-300:]))
    raise TimingError('the plugins did not stay as set for %s' % arm)


class Shopper:
    def __init__(self, store, checkout):
        self.store, self.checkout = store.rstrip('/'), checkout
        self.web = urllib.request.build_opener(urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()))
        self.nonce = ''

    def send(self, path, body=None):
        """(milliseconds from request to last byte, text)"""
        headers = {'User-Agent': 'Mozilla/5.0 (checkout timing)', 'Accept': '*/*'}
        if body is not None:
            headers.update({'Content-Type': 'application/json', 'Nonce': self.nonce})
        request = urllib.request.Request(self.store + path, None if body is None else json.dumps(body).encode(), headers)
        started = time.perf_counter()
        try:
            with self.web.open(request, timeout=120) as answer:
                text = answer.read()
                ms = (time.perf_counter() - started) * 1000
                self.nonce = answer.headers.get('Nonce') or self.nonce
        except urllib.error.HTTPError as error:
            raise TimingError('%s answered %d: %s' % (path, error.code, error.read()[:300].decode('utf-8', 'replace')))
        return ms, text.decode('utf-8', 'replace')

    def buy(self, product, pay, country):
        api = '/wp-json/wc/store/v1/'
        self.send(api + 'cart')
        self.send(api + 'cart/add-item', {'id': product, 'quantity': 1})
        page, _ = self.send(self.checkout)
        address = dict({'first_name': 'Timing', 'last_name': 'Test', 'address_1': '1 Main St', 'city': 'Fresno', 'postcode': '93650', 'phone': '5551234567'}, **country)
        place, text = self.send(api + 'checkout', {
            'billing_address': dict(address, email='timing@example.com'), 'shipping_address': address, 'payment_method': pay})
        if not json.loads(text).get('order_id'):
            raise TimingError('no order was placed: ' + text[:300])
        return page, place


def main(argv=None):
    parser = argparse.ArgumentParser(description='Times the checkout of a copy of the store, arm by arm.')
    parser.add_argument('--store', required=True, help="the copy's address")
    parser.add_argument('--wp', required=True, help='how to run WP-CLI on the copy, e.g. "wp --path=/var/www/copy"')
    parser.add_argument('--product', required=True, type=int, help='the id of a simple product in stock')
    parser.add_argument('--out', default='timings.csv')
    parser.add_argument('--rounds', type=int, default=12)
    parser.add_argument('--each', type=int, default=3, help='orders per arm per round')
    parser.add_argument('--checkout', default='/checkout/', help='the path of the checkout page')
    parser.add_argument('--pay', default='cod')
    parser.add_argument('--country', default='US')
    parser.add_argument('--state', default='CA')
    options = parser.parse_args(argv)
    wp = shlex.split(options.wp)
    rows = []
    try:
        for turn in range(options.rounds):
            for at in range(len(ARMS)):
                arm = ARMS[(at + turn) % len(ARMS)]
                switch(wp, arm)
                # The first order after a switch fills the caches and is not counted.
                for n in range(options.each + 1):
                    page, place = Shopper(options.store, options.checkout).buy(options.product, options.pay, {'country': options.country, 'state': options.state})
                    if n:
                        for step, ms in (('checkout_page', page), ('place_order', place)):
                            rows.append(('%s-%d-%d-%s' % (arm, turn + 1, n, step), arm, step, '%.1f' % ms))
            print('round %d of %d' % (turn + 1, options.rounds), file=sys.stderr)
    except (TimingError, OSError, ValueError) as error:
        print('timings.py: %s' % error, file=sys.stderr)
        return 2
    with open(options.out, 'w', encoding='utf-8', newline='') as handle:
        writer = csv.writer(handle, lineterminator='\n')
        writer.writerow(('sample_id', 'arm', 'step', 'ms'))
        writer.writerows(rows)
    print('%d timings in %s' % (len(rows), options.out))
    return 0


if __name__ == '__main__':
    sys.exit(main())
