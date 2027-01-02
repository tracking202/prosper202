"""A release's installed, filled database, kept as a dump so that later runs start from the same bytes."""
import hashlib
import json
import os
import shutil
import subprocess
import time
from pathlib import Path

from . import seed, site
from .origins import HERE, REPO, version_of_tree

CLICKS = 2000


def sha256(path):
    digest = hashlib.sha256()
    with open(path, "rb") as f:
        while chunk := f.read(1 << 20):
            digest.update(chunk)
    return digest.hexdigest()


def customizations(origin):
    """The changes an operator made to this database, or none."""
    if "customizations" not in origin:
        return None
    return json.loads((HERE / origin["customizations"]).read_text())


def recipe(origin, clicks, server_version):
    """What decides a fixture's content, apart from when it was made."""
    sources = hashlib.sha256((HERE / "ub/seed.py").read_bytes())
    sources.update(json.dumps(customizations(origin), sort_keys=True).encode())
    return {"origin": origin["id"], "commit": origin["commit"], "version": origin["version"], "clicks": clicks,
            "server": server_version, "sources": sources.hexdigest()}


def problem(directory, wanted):
    """Why the fixture there cannot stand for `wanted`, or None when it can."""
    manifest = Path(directory) / "manifest.json"
    if not manifest.is_file():
        return "there is none"
    found = json.loads(manifest.read_text())
    for key, value in wanted.items():
        if found.get("recipe", {}).get(key) != value:
            return f"its {key} is {found.get('recipe', {}).get(key)!r}, not {value!r}"
    dump = Path(directory) / "database.sql.gz"
    if not dump.is_file():
        return "its dump is gone"
    if sha256(dump) != found.get("sha256"):
        return "its dump is not the one the manifest names"
    return None


class Workshop:
    """The server, the directories and the ports one run uses."""

    def __init__(self, server, work, fixtures, env, port):
        self.server, self.work, self.fixtures = server, Path(work), Path(fixtures)
        self.env, self.port = env, port
        self.server_version = server.version()

    def php(self, origin):
        """This origin's interpreter: today's, or the one its variable names (php7.4 when none does)."""
        return "php" if origin["php"] == "php" else os.environ.get(origin["php"]) or "php7.4"

    def source(self, origin):
        """The release's files, unpacked once per commit."""
        tree = self.work / "sources" / f"{origin['commit'][:12]}"
        if not (tree / ".unpacked").is_file():
            site.unpack_origin(origin, tree)
            (tree / ".unpacked").touch()
        found = version_of_tree(tree, origin["version_file"])
        if found != origin["version"]:
            raise site.SiteError(f"{origin['id']}'s {origin['version_file']} names {found}, not {origin['version']}")
        return tree

    def copy(self, source, name, database, port=None):
        """An install of its own, configured for this database, through the tap when its port is given."""
        tree = self.work / "installs" / name
        shutil.rmtree(tree, ignore_errors=True)
        tree.parent.mkdir(parents=True, exist_ok=True)
        subprocess.run(["cp", "-a", str(source), str(tree)], check=True)
        (tree / ".unpacked").unlink(missing_ok=True)
        site.write_config(tree, self.server, database, port)
        return tree

    def install(self, origin, tree, database):
        self.server.recreate(database)
        if origin["installer"] == "legacy":
            with site.Site(tree, self.php(origin), self.port, self.work, self.env) as running:
                site.install_legacy(running)
        else:
            # The release's own script, run in its own tree.
            site.install_current(tree / "tests/fixtures/agent-eval/ci/install-instance.sh", tree, self.server, database,
                                 self.port, self.work, self.env)
        stored = self.server.one("SELECT version FROM 202_version", database)
        if stored != origin["version"]:
            raise site.SiteError(f"{origin['id']} installed, but 202_version reads {stored}")

    def fixture(self, origin, clicks):
        """The fixture's directory and manifest: the one kept, or a new one."""
        flavour = "mariadb" if "MariaDB" in self.server_version else "mysql"
        directory = self.fixtures / f"{origin['id']}-{clicks}-{flavour}"
        wanted = recipe(origin, clicks, self.server_version)
        why = problem(directory, wanted)
        if why is None:
            return directory, json.loads((directory / "manifest.json").read_text()), None
        directory.mkdir(parents=True, exist_ok=True)
        (directory / "manifest.json").unlink(missing_ok=True)
        database = f"p202_ub_{origin['id'].replace('.', '').replace('-', '')}_build_test"
        tree = self.copy(self.source(origin), f"{origin['id']}-build", database)
        self.install(origin, tree, database)
        now = int(time.time())
        seed.seed(self.server, database, origin["version"], clicks, now)
        custom = customizations(origin)
        if custom:
            self.server.run(";\n".join(custom["sql"]), database)
        rows = {t: int(self.server.one(f"SELECT COUNT(*) FROM `{t}`", database)) for t in self.server.columns(database)}
        self.server.dump(database, directory / "database.sql.gz")
        manifest = {"recipe": wanted, "made_at": now, "origin_php": self.php_version(self.php(origin)),
                    "sha256": sha256(directory / "database.sql.gz"), "bytes": os.path.getsize(directory / "database.sql.gz"),
                    "rows": {t: n for t, n in rows.items() if n}}
        (directory / "manifest.json").write_text(json.dumps(manifest, indent=1, sort_keys=True) + "\n")
        self.server.drop(database)
        shutil.rmtree(tree)
        return directory, manifest, why

    def php_version(self, php):
        done = subprocess.run([php, "-r", "echo PHP_VERSION;"], capture_output=True, text=True, env=self.env)
        if done.returncode != 0:
            raise site.SiteError(f"{php} does not run: {done.stderr.strip()[:300]}")
        return done.stdout.strip()

    def target(self, zip_path):
        """This checkout's release ZIP, unpacked as its user would."""
        tree = self.work / "target" / sha256(zip_path)[:12]
        if not (tree / "prosper202").is_dir():
            shutil.rmtree(tree, ignore_errors=True)
            tree.mkdir(parents=True)
            subprocess.run(["unzip", "-q", str(zip_path), "-d", str(tree)], check=True)
        return tree / "prosper202"

    def fresh(self, target, database):
        """A new install of the target, to compare an upgraded one with."""
        tree = self.copy(target, "fresh", database)
        self.server.recreate(database)
        site.install_current(REPO / "tests/fixtures/agent-eval/ci/install-instance.sh", tree, self.server, database,
                             self.port, self.work, self.env)
        return tree
