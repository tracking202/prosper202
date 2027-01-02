"""One install: its files, its PHP server, and what an operator does to it over HTTP."""
import http.client
import os
import re
import shutil
import signal
import subprocess
import time
import urllib.parse
from html.parser import HTMLParser
from pathlib import Path

from .db import GUARD
from .origins import REPO

ACCOUNT = {"user_email": "ub@example.com", "user_name": "ubadmin", "user_pass": "ub-secret-1",
           "verify_user_pass": "ub-secret-1", "user_timezone": "America/New_York"}
LICENCE = "upgrade-baseline"
WORKERS = "8"


class SiteError(RuntimeError):
    pass


def offline_env():
    """The environment tests/live/guard.sh gives every pass: no host reached by name."""
    done = subprocess.run(["bash", "-c", '. "$1"; env -0', "_", GUARD], capture_output=True, text=True, check=True)
    return dict(v.split("=", 1) for v in done.stdout.split("\0") if "=" in v)


def write_config(tree, server, database, port=None):
    """202-config.php from the release's own sample, its values as plain strings: releases read
    and rewrite the file with patterns. `port` is the tap's, where the statements are to be seen."""
    source = (Path(tree) / "202-config-sample.php").read_text()
    host = f"{server.host}:{port or server.port}"
    values = {"dbname": database, "dbuser": server.user, "dbpass": server.password, "dbhost": host, "dbhostro": host, "mchost": "127.0.0.1"}
    for name, value in values.items():
        quoted = value.replace("\\", "\\\\").replace("'", "\\'")
        source, n = re.subn(rf"^\${name} = '[^']*'", lambda _: f"${name} = '{quoted}'", source, flags=re.M)
        if n != 1:
            raise SiteError(f"202-config-sample.php has {n} ${name} lines")
    (Path(tree) / "202-config.php").write_text(source)


class Form(HTMLParser):
    """The fields a browser submits from the form with this id, or the first POST form."""

    def __init__(self, form_id=None):
        super().__init__()
        self.form_id, self.fields, self.inside, self.found = form_id, {}, False, False

    def handle_starttag(self, tag, attrs):
        a = dict(attrs)
        if tag == "form" and not self.found:
            self.inside = a.get("id") == self.form_id if self.form_id else (a.get("method") or "").lower() == "post"
            self.found = self.inside
        elif tag == "input" and self.inside and a.get("name"):
            kind = (a.get("type") or "text").lower()
            if kind in ("submit", "button", "image", "reset", "file") or (kind in ("radio", "checkbox") and "checked" not in a):
                return
            self.fields[a["name"]] = a.get("value") or ("on" if kind in ("radio", "checkbox") else "")

    def handle_endtag(self, tag):
        if tag == "form":
            self.inside = False


def form_fields(html, form_id=None):
    form = Form(form_id)
    form.feed(html)
    return form.fields if form.found else None


class Browser:
    """One signed-in person: cookies kept, redirects not followed."""

    def __init__(self, port):
        self.port, self.cookies = port, {}

    def request(self, path, fields=None, timeout=1800):
        connection = http.client.HTTPConnection("127.0.0.1", self.port, timeout=timeout)
        headers = {"Cookie": "; ".join(f"{k}={v}" for k, v in self.cookies.items()), "User-Agent": "Mozilla/5.0 upgrade-baseline"}
        body = None
        if fields is not None:
            body = urllib.parse.urlencode(fields)
            headers["Content-Type"] = "application/x-www-form-urlencoded"
        try:
            connection.request("POST" if body is not None else "GET", path, body, headers)
            answer = connection.getresponse()
            text = answer.read().decode("utf-8", "replace")
        finally:
            connection.close()
        for cookie in answer.headers.get_all("Set-Cookie") or []:
            name, _, value = cookie.split(";", 1)[0].partition("=")
            self.cookies[name.strip()] = value.strip()
        return answer.status, answer.headers, text


class Site:
    def __init__(self, tree, php, port, work, env):
        self.tree, self.php, self.port, self.work = Path(tree), php, port, Path(work)
        self.log = self.work / f"server-{port}.log"
        self.env = {**env, "PHP_CLI_SERVER_WORKERS": WORKERS, "P202_TRUSTED_PROXIES": "127.0.0.1,::1"}
        self.process = None

    def start(self):
        self.log.write_text("")
        with open(self.log, "ab") as log:
            self.process = subprocess.Popen([self.php, "-S", f"127.0.0.1:{self.port}", "-t", str(self.tree)],
                                            cwd=self.tree, stdout=log, stderr=log, env=self.env, start_new_session=True)
        for _ in range(120):
            try:
                http.client.HTTPConnection("127.0.0.1", self.port, timeout=5).connect()
                return self
            except OSError:
                if self.process.poll() is not None:
                    break
                time.sleep(0.25)
        raise SiteError(f"{self.php} did not serve {self.tree}: {self.log.read_text()[-500:]}")

    def stop(self):
        if self.process and self.process.poll() is None:
            self.process.terminate()
            try:
                self.process.wait(20)
            except subprocess.TimeoutExpired:
                pass
            # The built-in server's workers outlive it unless the group goes.
            try:
                os.killpg(self.process.pid, signal.SIGKILL)
            except ProcessLookupError:
                pass
            self.process.wait()
        self.process = None

    def __enter__(self):
        return self.start()

    def __exit__(self, *_):
        self.stop()

    def errors(self):
        """What the upgrade or PHP logged: a step that did not converge, whatever the page said."""
        pattern = re.compile(r"Prosper202 upgrade|PHP (?:Fatal|Warning|Parse)")
        return [line for line in self.log.read_text(errors="replace").splitlines() if pattern.search(line)]

    def failures(self):
        """Each different failure PHP or the install logged, and how often, most first."""
        pattern = re.compile(r"PHP (?:Fatal|Parse|Warning)|Uncaught|statement failed|query failed|Unknown column|doesn't exist|ERROR", re.I)
        found = {}
        for line in self.log.read_text(errors="replace").splitlines():
            if pattern.search(line):
                line = re.sub(r"^\[\d+\] \[[^\]]*\] |" + re.escape(str(self.tree)) + "|\\bub-\\d+|(?<![.\\w])\\d{4,}", "", line)[:260]
                found[line] = found.get(line, 0) + 1
        return dict(sorted(found.items(), key=lambda e: -e[1])[:12])

    def browser(self):
        return Browser(self.port)

    def sign_in(self):
        """A signed-in Browser, through the login page of whichever release this is."""
        browser = self.browser()
        status, _, page = browser.request("/202-login.php")
        fields = form_fields(page)
        if status != 200 or fields is None:
            raise SiteError(f"202-login.php answered {status} with no form")
        fields.pop("remember_me", None)
        fields.update(user_name=ACCOUNT["user_name"], user_pass=ACCOUNT["user_pass"])
        status, headers, page = browser.request("/202-login.php", fields)
        if status not in (302, 303) or "202-login" in (headers.get("Location") or ""):
            said = re.search(r'class="[^"]*(?:error|danger)[^"]*"[^>]*>\s*([^<]{3,200})', page)
            raise SiteError(f"sign-in answered {status} {headers.get('Location')}: {said and said.group(1)}")
        return browser

    def upgrade_page(self, before_submit=None):
        """GET the upgrade page, call before_submit, and submit the page's own form, timed."""
        browser = self.browser()
        status, headers, page = browser.request("/202-config/upgrade.php")
        if status in (301, 302, 303):
            return {"status": status, "needed": False, "seconds": 0.0, "page": page}
        fields = form_fields(page, "upgrade-form")
        if status != 200 or not fields or not fields.get("token"):
            raise SiteError(f"the upgrade page answered {status} with no upgrade form: {text_of(page)[:400]}")
        if before_submit:
            before_submit()
        started = time.monotonic()
        status, _, page = browser.request("/202-config/upgrade.php", fields)
        return {"status": status, "needed": True, "seconds": time.monotonic() - started, "page": page,
                "success": status == 200 and "Success!" in page}


def text_of(page):
    page = re.sub(r"<(script|style)\b.*?</\1>", " ", page, flags=re.S | re.I)
    return re.sub(r"\s+", " ", re.sub(r"<[^>]+>", " ", page)).strip()


def install_legacy(site):
    """The installer before 1.9.57: one form, no key check, no token."""
    browser = site.browser()
    browser.cookies["user_api"] = LICENCE
    status, _, page = browser.request("/202-config/install.php")
    fields = {**ACCOUNT, "user_api": LICENCE}
    token = (form_fields(page) or {}).get("token")
    if token:
        fields["token"] = token
    status, _, page = browser.request("/202-config/install.php", fields)
    if status != 200 or "Success!" not in page:
        raise SiteError(f"the installer answered {status}: {text_of(page)[:400]}")


def install_current(script, tree, server, database, port, work, env):
    """The release's own headless installer, as its CI runs it. Returns when its server is stopped."""
    runtime = Path(work) / f"install-{port}"
    runtime.mkdir(parents=True, exist_ok=True)
    done = subprocess.run(["bash", str(script)], cwd=tree, capture_output=True, text=True, env={
        **env, "P202_DB_HOST": server.host, "P202_DB_PORT": str(server.port), "P202_DB_NAME": database,
        "P202_DB_USER": server.user, "P202_DB_PASS": server.password, "P202_HTTP_PORT": str(port),
        "P202_ADMIN_EMAIL": ACCOUNT["user_email"], "P202_ADMIN_NAME": ACCOUNT["user_name"], "P202_ADMIN_PASS": ACCOUNT["user_pass"],
        "P202_CUSTOMER_KEY": LICENCE, "P202_EVAL_RUNTIME_DIR": str(runtime)})
    pid = runtime / "php-server.pid"
    if pid.is_file():
        subprocess.run(["pkill", "-P", pid.read_text().strip()], check=False)
        subprocess.run(["kill", pid.read_text().strip()], check=False)
    if done.returncode != 0:
        raise SiteError(f"the installer failed: {done.stderr.strip()[-800:]}")


def unpack_origin(origin, tree):
    """The release's files as its commit has them, with its own locked libraries."""
    tree = Path(tree)
    shutil.rmtree(tree, ignore_errors=True)
    tree.mkdir(parents=True)
    repo = origin.get("tree", str(REPO))
    archive = subprocess.Popen(["git", "-C", repo, "archive", origin["commit"]], stdout=subprocess.PIPE)
    subprocess.run(["tar", "-x", "-C", str(tree)], stdin=archive.stdout, check=True)
    if archive.wait() != 0:
        raise SiteError(f"git archive {origin['commit']} failed")
    if (tree / "composer.lock").is_file() and not (tree / "vendor/autoload.php").is_file():
        done = subprocess.run(["composer", "install", "--no-dev", "--optimize-autoloader", "--no-interaction", "--quiet"],
                              cwd=tree, capture_output=True, text=True, env={**os.environ, "COMPOSER_ALLOW_SUPERUSER": "1"})
        if done.returncode != 0:
            raise SiteError(f"composer install for {origin['id']}: {done.stderr[-600:]}")
