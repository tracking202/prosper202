#!/usr/bin/env python3
"""An example Prosper202 extension: counts conversions per campaign.

Its guide is documentation/features/extensions.md. Python's standard library
only. It speaks plain http on 127.0.0.1; put a TLS server for the manifest's
base_url in front of it.

    P202_URL=https://track.example.org \\
    P202_API_KEY=ext_... P202_SIGNING_SECRET=whsec_... \\
    python3 service.py [port] [database file]

P202_URL is the install's address. The key and the secret are shown once,
when the extension is turned on.
"""
import base64
import hashlib
import hmac
import json
import os
import sqlite3
import sys
import time
import urllib.request
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer

EXTENSION_ID = "com.example.conversion-counter"
MAX_BODY = 1 << 20
P202_URL = os.environ["P202_URL"].rstrip("/")
P202_ORIGIN = "/".join(P202_URL.split("/")[:3])
API_KEY = os.environ["P202_API_KEY"]
SECRET = os.environ["P202_SIGNING_SECRET"]
KEY = base64.b64decode(SECRET.removeprefix("whsec_"), validate=True)
DATABASE = sys.argv[2] if len(sys.argv) > 2 else "conversion-counter.sqlite3"

PAGE = """<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<title>Conversion Counter</title>
<style>
body { font: 15px/1.5 system-ui, sans-serif; margin: 12px; }
body.dark { color: #e5e7eb; }
strong { font-size: 28px; }
</style>
</head>
<body>
<div id="out">Loading</div>
<script>
'use strict';
const install = "@ORIGIN@";
const out = document.getElementById('out');
let context = {};
const send = (message) => window.parent.postMessage({ v: 1, ...message }, install);

async function show(token) {
    // The token names the account and the slot; the campaign comes from it, not from this page.
    const answer = await fetch('/ui/count', { headers: { Authorization: 'Bearer ' + token } });
    const data = await answer.json();
    out.textContent = '';
    if (!answer.ok) {
        out.textContent = data.error;
    } else {
        const count = document.createElement('strong');
        count.textContent = data.count;
        out.append(count, ' ' + data.label + (data.campaign_id ? ' for campaign ' + data.campaign_id : ''));
    }
    // The body with its margins: the document itself is never shorter than the frame.
    send({ type: 'p202.resize', height: Math.ceil(document.body.getBoundingClientRect().height) + 24 });
}

window.addEventListener('message', (event) => {
    // Only this install's page, and only the window that holds this one.
    if (event.origin !== install || event.source !== window.parent || !event.data || event.data.v !== 1) return;
    const message = event.data;
    if (message.type === 'p202.hello') send({ type: 'p202.ready' });
    if (message.type === 'p202.init') context = message.context;
    if (message.theme) document.body.classList.toggle('dark', message.theme === 'dark');
    if (message.token) {
        show(message.token);
        // A token lasts two minutes; ask for the next one a little before.
        setTimeout(() => send({ type: 'p202.token' }), 100000);
    }
});
</script>
</body>
</html>
"""


def database():
    db = sqlite3.connect(DATABASE, timeout=10)
    db.execute("CREATE TABLE IF NOT EXISTS seen (id TEXT PRIMARY KEY)")
    db.execute("CREATE TABLE IF NOT EXISTS counts (campaign_id INTEGER PRIMARY KEY, conversions INTEGER NOT NULL)")
    return db


def signed_by_prosper202(headers, body):
    """The Standard Webhooks check: whole body, five minutes, any of the signatures."""
    message_id, sent = headers.get("webhook-id", ""), headers.get("webhook-timestamp", "")
    if not message_id or not sent.isdecimal() or abs(time.time() - int(sent)) > 300:
        return False
    signed = message_id.encode() + b"." + sent.encode() + b"." + body
    want = "v1," + base64.b64encode(hmac.new(KEY, signed, hashlib.sha256).digest()).decode()
    return any(hmac.compare_digest(want.encode(), given.encode()) for given in headers.get("webhook-signature", "").split(" "))


def slot_claims(authorization):
    """The claims of a slot token, or None: HS256 with the signing secret, for this extension, not ended."""
    def part(text):
        return base64.urlsafe_b64decode(text + "=" * (-len(text) % 4))
    try:
        head, payload, signature = authorization.removeprefix("Bearer ").split(".")
        want = hmac.new(KEY, (head + "." + payload).encode(), hashlib.sha256).digest()
        if not hmac.compare_digest(want, part(signature)):
            return None
        header, claims = json.loads(part(head)), json.loads(part(payload))
        if header != {"alg": "HS256", "typ": "p202-slot+jwt"} or claims["aud"] != EXTENSION_ID or claims["exp"] < time.time():
            return None
        return claims
    except (ValueError, KeyError, TypeError):
        return None


def ask_prosper202(path):
    """One GET of the API with the extension's own key, held to what it was granted."""
    request = urllib.request.Request(P202_URL + "/api/v3" + path, headers={"Authorization": "Bearer " + API_KEY})
    with urllib.request.urlopen(request, timeout=10) as answer:
        return json.load(answer)["data"]


class Service(BaseHTTPRequestHandler):
    def answer(self, status, value, content_type="application/json", headers=()):
        body = value.encode() if isinstance(value, str) else json.dumps(value).encode()
        self.send_response(status)
        self.send_header("Content-Type", content_type)
        self.send_header("Content-Length", str(len(body)))
        self.send_header("Cache-Control", "no-store")
        for name, text in headers:
            self.send_header(name, text)
        self.end_headers()
        self.wfile.write(body)

    def do_GET(self):
        if self.path == "/health":
            database().close()
            self.answer(200, {"status": "ok"})
        elif self.path == "/ui":
            self.answer(200, PAGE.replace("@ORIGIN@", P202_ORIGIN), "text/html; charset=utf-8", [
                # Only this install may frame the page.
                ("Content-Security-Policy", "default-src 'none'; script-src 'unsafe-inline'; style-src 'unsafe-inline';"
                 " connect-src 'self'; frame-ancestors " + P202_ORIGIN),
            ])
        elif self.path == "/ui/count":
            claims = slot_claims(self.headers.get("Authorization", ""))
            if claims is None:
                self.answer(401, {"error": "The slot token is not valid."})
                return
            campaign = claims["context"].get("campaign_id")
            db = database()
            if campaign is None:
                count = db.execute("SELECT COALESCE(SUM(conversions), 0) FROM counts").fetchone()[0]
            else:
                row = db.execute("SELECT conversions FROM counts WHERE campaign_id = ?", (campaign,)).fetchone()
                count = row[0] if row else 0
            db.close()
            try:
                label = ask_prosper202("/extensions/self")["settings"]["label"]
            except (OSError, ValueError, KeyError):
                label = "conversions"
            self.answer(200, {"count": count, "campaign_id": campaign, "label": label})
        else:
            self.answer(404, {"error": "Not found"})

    def do_POST(self):
        length = self.headers.get("Content-Length", "")
        if not length.isdecimal() or int(length) > MAX_BODY:
            self.answer(413, {"error": "The body is too large"})
            return
        body = self.rfile.read(int(length))
        if not signed_by_prosper202(self.headers, body):
            self.answer(401, {"error": "The signature is not valid"})
            return
        message = json.loads(body)
        if self.path == "/events" and message["type"] == "conversion.recorded.v1":
            # Every sale is counted. One whose payload's consent_withheld is not false must never be passed on.
            self.count(self.headers["webhook-id"], message["data"]["payload"]["campaign_id"])
            self.answer(200, {"received": True})
        elif self.path == "/migrate" and message["type"] == "extension.migrate.v1":
            # The records' layout has not changed yet, in either direction. A
            # later version changes its own tables here, and answers 2xx only
            # once that is done: Prosper202 moves to the new version after it.
            database().close()
            self.answer(200, {"migrated": message["data"]["to_version"]})
        elif self.path == "/uninstall" and message["type"] == "extension.uninstall.v1":
            db = database()
            with db:
                db.execute("DELETE FROM counts")
                db.execute("DELETE FROM seen")
            db.close()
            self.answer(200, {"deleted": True})
        else:
            self.answer(404, {"error": "Not found"})

    def count(self, message_id, campaign_id):
        """Once per event: a delivery is sent again with the same id when its answer was lost."""
        db = database()
        with db:
            if db.execute("INSERT OR IGNORE INTO seen (id) VALUES (?)", (message_id,)).rowcount == 1:
                db.execute(
                    "INSERT INTO counts (campaign_id, conversions) VALUES (?, 1)"
                    " ON CONFLICT (campaign_id) DO UPDATE SET conversions = conversions + 1",
                    (campaign_id,),
                )
        db.close()

    def log_message(self, format, *args):
        sys.stderr.write("%s %s\n" % (self.command, format % args))


if __name__ == "__main__":
    port = int(sys.argv[1]) if len(sys.argv) > 1 else 8808
    ThreadingHTTPServer(("127.0.0.1", port), Service).serve_forever()
