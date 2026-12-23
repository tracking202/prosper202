#!/usr/bin/env python3
"""A local stand-in for my.tracking202.com's licence endpoints, over TLS.

It follows section 8 of the licence format: it checks the form fields and the
key as the portal does, and answers with the documents the test signed and
wrote to --serve-dir.

  POST /api/v2/entitlements/issue      form fields key, install_id, tracking_domain, p202_version
      200 with issue.json when the key is --key; 404 {"code":404} for another key;
      422 naming the field for an install_id or tracking_domain that is not one, or a reissue that is not 1;
      200 {"checked":false} when there is no issue.json
      with reissue=1 and a reissue.json, that one is issued from then on; again within 24 hours
      it is answered as any other request
  GET  /api/v2/entitlements/documents  documents.json, or {"checked":false}
  POST /entitlements/v1/renew          a hosting partner's own service, on the same port: form field entitlement
      200 with renew.json; 404 {"code":404} for a licence that is not held.txt's; {"checked":false} without renew.json
  GET  /entitlements/v1/documents      partner-documents.json, or {"checked":false}
  override.json {"status":500,"body":"..."} answers them all, for the answers the portal never means to give

Control: GET /control/requests lists every request with its path, query and body.

Usage: fake_portal.py --tls-dir DIR --serve-dir DIR --key KEY
It takes a free port, writes DIR/cert.pem and prints "READY <port>".
"""
import argparse
import json
import os
import re
import ssl
import subprocess
import threading
import time
import urllib.parse
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer

LOCK = threading.Lock()
REQUESTS = []
ISSUE = '/api/v2/entitlements/issue'
DOCUMENTS = '/api/v2/entitlements/documents'
PARTNER_RENEW = '/entitlements/v1/renew'
PARTNER_DOCUMENTS = '/entitlements/v1/documents'


class Handler(BaseHTTPRequestHandler):
    def log_message(self, fmt, *args):
        pass

    def _send(self, status, body):
        raw = body.encode() if isinstance(body, str) else json.dumps(body).encode()
        self.send_response(status)
        self.send_header('Content-Type', 'application/json')
        self.send_header('Content-Length', str(len(raw)))
        if 300 <= status < 400:
            self.send_header('Location', 'https://127.0.0.1:%d%s' % (self.server.server_address[1], DOCUMENTS))
        self.end_headers()
        self.wfile.write(raw)

    def _served(self, name):
        path = os.path.join(self.server.options.serve_dir, name)
        if not os.path.exists(path):
            return None
        with open(path) as f:
            return json.load(f)

    def _answer(self, body):
        url = urllib.parse.urlsplit(self.path)
        with LOCK:
            REQUESTS.append({'method': self.command, 'path': url.path, 'query': url.query, 'body': body,
                             'headers': json.dumps(dict(self.headers))})
        override = self._served('override.json')
        if override is not None:
            return self._send(override['status'], override['body'])
        unchecked = {'code': 200, 'msg': 'Entitlement not checked', 'checked': False}
        if self.command == 'GET' and url.path == DOCUMENTS:
            return self._send(200, self._served('documents.json') or unchecked)
        if self.command == 'GET' and url.path == PARTNER_DOCUMENTS:
            return self._send(200, self._served('partner-documents.json') or unchecked)
        if self.command == 'POST' and url.path == PARTNER_RENEW:
            sent = urllib.parse.parse_qs(body).get('entitlement', [''])[0]
            with open(os.path.join(self.server.options.serve_dir, 'held.txt')) as f:
                if sent != f.read():
                    return self._send(404, {'code': 404, 'msg': 'That licence was not issued here'})
            return self._send(200, self._served('renew.json') or unchecked)
        if self.command != 'POST' or url.path != ISSUE:
            return self._send(404, {'message': 'Not Found'})
        form = {k: v[0] for k, v in urllib.parse.parse_qs(body).items()}
        if not re.fullmatch(r'ins_[0-9a-f]{32}', form.get('install_id', '')):
            return self._send(422, {'code': 422, 'msg': 'install_id is not an install id', 'field': 'install_id'})
        if not re.fullmatch(r'[a-z0-9-]+(\.[a-z0-9-]+)+', form.get('tracking_domain', '')):
            return self._send(422, {'code': 422, 'msg': 'tracking_domain is not a domain', 'field': 'tracking_domain'})
        # An empty one counts, so parse_qs is asked to keep it.
        reissue = urllib.parse.parse_qs(body, keep_blank_values=True).get('reissue')
        if reissue is not None and reissue[0] != '1':
            return self._send(422, {'code': 422, 'msg': 'reissue must be 1, or left out', 'field': 'reissue'})
        if form.get('key') != self.server.options.key:
            return self._send(404, {'code': 404, 'msg': 'Key not found'})
        if form.get('reissue') == '1':
            with LOCK:
                minted = os.path.join(self.server.options.serve_dir, 'reissue.json')
                if os.path.exists(minted) and time.time() - self.server.reissued_at >= 86400:
                    os.replace(minted, os.path.join(self.server.options.serve_dir, 'issue.json'))
                    self.server.reissued_at = time.time()
        return self._send(200, self._served('issue.json') or unchecked)

    def do_POST(self):
        self._answer(self.rfile.read(int(self.headers.get('Content-Length', '0'))).decode())

    def do_GET(self):
        if self.path == '/control/requests':
            with LOCK:
                return self._send(200, {'requests': REQUESTS})
        self._answer('')


def main():
    parser = argparse.ArgumentParser()
    parser.add_argument('--tls-dir', required=True)
    parser.add_argument('--serve-dir', required=True)
    parser.add_argument('--key', required=True)
    options = parser.parse_args()
    cert, key = os.path.join(options.tls_dir, 'cert.pem'), os.path.join(options.tls_dir, 'key.pem')
    os.makedirs(options.tls_dir, exist_ok=True)
    if not os.path.exists(cert):
        subprocess.run(['openssl', 'req', '-x509', '-newkey', 'rsa:2048', '-nodes', '-keyout', key, '-out', cert,
                        '-days', '2', '-subj', '/CN=127.0.0.1', '-addext', 'subjectAltName=IP:127.0.0.1',
                        '-addext', 'basicConstraints=critical,CA:TRUE'], check=True, capture_output=True)
    server = ThreadingHTTPServer(('127.0.0.1', 0), Handler)
    server.options = options
    server.reissued_at = 0
    context = ssl.SSLContext(ssl.PROTOCOL_TLS_SERVER)
    context.load_cert_chain(cert, key)
    server.socket = context.wrap_socket(server.socket, server_side=True)
    print('READY %d' % server.server_address[1], flush=True)
    server.serve_forever()


if __name__ == '__main__':
    main()
