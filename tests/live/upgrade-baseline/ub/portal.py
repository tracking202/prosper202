"""my.prosper202.com and my.tracking202.com for an install under test, over verified TLS.

Answers the licence check, the release feed the 1-click updaters read, and the
upgrade ZIP it names. Both names point here in /etc/hosts while it runs; the
certificate is trusted through PHP's own curl.cainfo, in the servers this
harness starts and nowhere else.
"""
import http.server
import json
import os
import re
import ssl
import subprocess
import threading
from pathlib import Path

NAMES = ("my.prosper202.com", "my.tracking202.com")
HOSTS = Path("/etc/hosts")
MARK = "# upgrade-baseline"
FEED = "/clickserver/currentversion/paid"
ZIP = "/upgrade-baseline/release.zip"


def feed(version, signature=""):
    signed = f"<signature>{signature}</signature>" if signature else ""
    return ('<?xml version="1.0" encoding="UTF-8"?><rss version="2.0"><channel><title>Prosper202</title>'
            f"<link>https://{NAMES[1]}/</link><description>Releases</description><item><title>{version}</title>"
            f"<link>https://{NAMES[1]}{ZIP}</link><description>{version}</description>{signed}</item></channel></rss>").encode()


class Portal:
    def __init__(self, directory):
        if os.environ.get("GITHUB_ACTIONS") != "true" and os.environ.get("P202_UB_EDIT_HOSTS") != "yes":
            raise SystemExit("This points my.prosper202.com and my.tracking202.com at this machine in /etc/hosts while it runs."
                             " On a machine that is yours to change, set P202_UB_EDIT_HOSTS=yes.")
        self.directory = Path(directory)
        self.release = None  # (version, path of the upgrade ZIP)
        self.requests = []
        self.server = None

    def start(self):
        self.directory.mkdir(parents=True, exist_ok=True)
        certificate, key = self.directory / "cert.pem", self.directory / "key.pem"
        subprocess.run(["openssl", "req", "-x509", "-newkey", "rsa:2048", "-nodes", "-days", "2", "-subj", f"/CN={NAMES[0]}",
                        "-addext", "subjectAltName=" + ",".join("DNS:" + n for n in NAMES),
                        "-keyout", str(key), "-out", str(certificate)], check=True, capture_output=True)
        ini = self.directory / "ini"
        ini.mkdir(exist_ok=True)
        (ini / "portal.ini").write_text(f'curl.cainfo = "{certificate}"\nopenssl.cafile = "{certificate}"\n')

        portal = self

        class Answer(http.server.BaseHTTPRequestHandler):
            def send(self, status, kind, body):
                self.send_response(status)
                self.send_header("Content-Type", kind)
                self.send_header("Content-Length", str(len(body)))
                self.end_headers()
                self.wfile.write(body)

            def do_POST(self):
                self.rfile.read(int(self.headers.get("Content-Length") or 0))
                portal.requests.append(("POST", self.path))
                if self.path.rstrip("/") == "/api/v2/validate-customers-key":
                    self.send(200, "application/json", json.dumps({"code": 200, "msg": "Key valid", "paid": True}).encode())
                else:
                    self.send(200, "application/json", b"{}")

            def do_GET(self):
                path = self.path.split("?")[0]
                portal.requests.append(("GET", path))
                if portal.release and path.rstrip("/") == FEED:
                    self.send(200, "application/rss+xml", feed(portal.release[0]))
                elif portal.release and path == ZIP:
                    self.send(200, "application/zip", Path(portal.release[1]).read_bytes())
                else:
                    self.send(200, "application/json", b"{}")

            def log_message(self, *args):
                pass

        context = ssl.SSLContext(ssl.PROTOCOL_TLS_SERVER)
        context.load_cert_chain(certificate, key)
        self.server = http.server.ThreadingHTTPServer(("127.0.0.1", 443), Answer)
        self.server.socket = context.wrap_socket(self.server.socket, server_side=True)
        threading.Thread(target=self.server.serve_forever, daemon=True).start()
        # Written in place: in a container /etc/hosts is a mount, which a rename cannot replace.
        HOSTS.write_text(without_marked(HOSTS.read_text()) + "".join(f"127.0.0.1 {n} {MARK}\n" for n in NAMES))
        return self

    def stop(self):
        HOSTS.write_text(without_marked(HOSTS.read_text()))
        if self.server:
            self.server.shutdown()
            self.server.server_close()

    @property
    def ini(self):
        return str(self.directory / "ini")


def without_marked(hosts):
    return re.sub(rf"^.*{re.escape(MARK)}\n", "", hosts, flags=re.M)
