#!/usr/bin/env python3
"""A local stand-in for S3, over TLS on 127.0.0.1, for the backup tests.

It checks each request's Signature Version 4 itself, from the request as it
arrived, and answers SignatureDoesNotMatch when it is wrong, as S3 does.
Objects and unfinished uploads are kept in memory.

  PUT/GET/HEAD/DELETE /<bucket>/<key>, and the multipart calls (?uploads,
  ?partNumber&uploadId, ?uploadId)

Control, unsigned:
  GET  /control/state    {"objects": {key: size}, "uploads": n, "requests": ["PUT key", ...]}
  GET  /control/object?key=...   an object's bytes
  POST /control/fail     {"match": "partNumber=2", "status": 500, "times": 1}: answer
                         that many requests whose method, path and query hold `match` with this
                         status; "error200": true answers 200 with an error body instead;
                         "after": true does what was asked first and then fails

Usage: fake_s3.py --tls-dir DIR --bucket NAME --access KEY --secret KEY --region REGION
It writes DIR/cert.pem (its own CA) and prints "READY <port>".
"""
import argparse
import hashlib
import hmac
import json
import os
import re
import ssl
import subprocess
import threading
import urllib.parse
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer

LOCK = threading.Lock()
OBJECTS, UPLOADS, REQUESTS, FAILURES = {}, {}, [], []


def mac(key, text):
    return hmac.new(key, text.encode(), hashlib.sha256).digest()


class Handler(BaseHTTPRequestHandler):
    protocol_version = 'HTTP/1.1'

    def log_message(self, *args):
        pass

    def answer(self, status, body=b'', headers=None):
        self.send_response(status)
        for name, value in (headers or {}).items():
            self.send_header(name, value)
        if 'Content-Length' not in (headers or {}):
            self.send_header('Content-Length', str(len(body)))
        self.end_headers()
        if self.command != 'HEAD':
            self.wfile.write(body)

    def error(self, status, code):
        # As S3 does, the message repeats the access key: a client must not pass it on.
        self.answer(status, f'<Error><Code>{code}</Code><AWSAccessKeyId>{ARGS.access}</AWSAccessKeyId></Error>'.encode())

    def signature_is_right(self, body):
        found = re.fullmatch(
            r'AWS4-HMAC-SHA256 Credential=([^/]+)/(\d{8})/([^/]+)/s3/aws4_request, SignedHeaders=([a-z0-9;-]+), '
            r'Signature=([0-9a-f]{64})', self.headers.get('Authorization', ''))
        if not found or found[1] != ARGS.access or found[3] != ARGS.region:
            return False
        names = found[4].split(';')
        if 'host' not in names or self.headers.get('x-amz-content-sha256') != hashlib.sha256(body).hexdigest():
            return False
        path, _, query = self.path.partition('?')
        pairs = sorted(p if '=' in p else p + '=' for p in query.split('&')) if query else []
        lines = ''.join(f'{n}:{self.headers.get(n, "").strip()}\n' for n in names)
        request = '\n'.join([self.command, path, '&'.join(pairs), lines, found[4], self.headers['x-amz-content-sha256']])
        scope = f'{found[2]}/{ARGS.region}/s3/aws4_request'
        text = '\n'.join(['AWS4-HMAC-SHA256', self.headers.get('x-amz-date', ''), scope,
                          hashlib.sha256(request.encode()).hexdigest()])
        key = ('AWS4' + ARGS.secret).encode()
        for part in (found[2], ARGS.region, 's3', 'aws4_request'):
            key = mac(key, part)
        return hmac.compare_digest(mac(key, text).hex(), found[5])

    def handle_any(self):
        body = self.rfile.read(int(self.headers.get('Content-Length') or 0))
        url = urllib.parse.urlsplit(self.path)
        query = dict(urllib.parse.parse_qsl(url.query, keep_blank_values=True))
        if url.path.startswith('/control/'):
            return self.control(url.path, query, body)
        with LOCK:
            REQUESTS.append(f'{self.command} {self.path}')
            failure = next((f for f in FAILURES if f['times'] > 0 and f['match'] in f'{self.command} {self.path}'), None)
            if failure:
                failure['times'] -= 1
        if failure and not failure.get('after'):
            if failure.get('error200'):
                return self.error(200, 'InternalError')
            return self.error(failure['status'], 'InternalError')
        if not self.signature_is_right(body):
            return self.error(403, 'SignatureDoesNotMatch')
        bucket, _, key = urllib.parse.unquote(url.path).lstrip('/').partition('/')
        if bucket != ARGS.bucket:
            return self.error(404, 'NoSuchBucket')
        with LOCK:
            status, text, headers = self.act(key, query, body)
        if failure:
            return self.error(failure['status'], 'InternalError')
        self.answer(status, text, headers)

    def act(self, key, query, body):
        etag = '"' + hashlib.md5(body).hexdigest() + '"'
        if self.command == 'POST' and 'uploads' in query:
            upload = f'up/{len(UPLOADS)}+{os.urandom(4).hex()}=='
            UPLOADS[upload] = (key, {})
            return 200, f'<InitiateMultipartUploadResult><UploadId>{upload}</UploadId></InitiateMultipartUploadResult>'.encode(), {}
        if 'uploadId' in query:
            if query['uploadId'] not in UPLOADS or UPLOADS[query['uploadId']][0] != key:
                return 404, b'<Error><Code>NoSuchUpload</Code></Error>', {}
            parts = UPLOADS[query['uploadId']][1]
            if self.command == 'PUT':
                parts[int(query['partNumber'])] = (etag, body)
                return 200, b'', {'ETag': etag}
            if self.command == 'DELETE':
                del UPLOADS[query['uploadId']]
                return 204, b'', {}
            asked = re.findall(r'<PartNumber>(\d+)</PartNumber><ETag>([^<]+)</ETag>', body.decode())
            asked = [(int(n), tag.replace('&quot;', '"')) for n, tag in asked]
            if asked != [(n, parts[n][0]) for n in sorted(parts)]:
                return 400, b'<Error><Code>InvalidPart</Code></Error>', {}
            OBJECTS[key] = b''.join(parts[n][1] for n in sorted(parts))
            del UPLOADS[query['uploadId']]
            return 200, b'<CompleteMultipartUploadResult></CompleteMultipartUploadResult>', {}
        if self.command == 'PUT':
            OBJECTS[key] = body
            return 200, b'', {'ETag': etag}
        if self.command == 'DELETE':
            OBJECTS.pop(key, None)
            return 204, b'', {}
        if key not in OBJECTS:
            return 404, b'<Error><Code>NoSuchKey</Code></Error>', {}
        return 200, OBJECTS[key], {'Content-Length': str(len(OBJECTS[key]))}

    def control(self, path, query, body):
        with LOCK:
            if path == '/control/fail':
                FAILURES.append(json.loads(body))
                return self.answer(200)
            if path == '/control/object':
                return self.answer(200, OBJECTS[query['key']])
            state = {'objects': {k: len(v) for k, v in OBJECTS.items()}, 'uploads': len(UPLOADS), 'requests': REQUESTS}
            self.answer(200, json.dumps(state).encode())

    do_GET = do_HEAD = do_PUT = do_POST = do_DELETE = handle_any


if __name__ == '__main__':
    parser = argparse.ArgumentParser()
    for name in ('tls-dir', 'bucket', 'access', 'secret', 'region'):
        parser.add_argument('--' + name, required=True)
    ARGS = parser.parse_args()
    cert, key = ARGS.tls_dir + '/cert.pem', ARGS.tls_dir + '/key.pem'
    subprocess.run(['openssl', 'req', '-x509', '-newkey', 'rsa:2048', '-nodes', '-keyout', key, '-out', cert, '-days', '2',
                    '-subj', '/CN=127.0.0.1', '-addext', 'subjectAltName=IP:127.0.0.1'], check=True, capture_output=True)
    server = ThreadingHTTPServer(('127.0.0.1', 0), Handler)
    context = ssl.SSLContext(ssl.PROTOCOL_TLS_SERVER)
    context.load_cert_chain(cert, key)
    server.socket = context.wrap_socket(server.socket, server_side=True)
    print('READY', server.server_address[1], flush=True)
    server.serve_forever()
