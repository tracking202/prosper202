"""Which releases an install can be upgraded from, and where each one says its version."""
import json
import os
import re
import subprocess
from pathlib import Path

HERE = Path(__file__).resolve().parent.parent
REPO = HERE.parents[2]

TAG = re.compile(r"\Av(\d+)\.(\d+)\.(\d+)\Z")

# connect.php held the version until 1.9.56, version.php since. Each pattern
# is anchored to its assignment: both files name other versions in comments.
VERSION_LINE = {
    "202-config/connect.php": re.compile(r"^\$version = '([0-9.]+)';", re.M),
    "202-config/version.php": re.compile(r"^\$version_string\s*=\s*'([0-9.]+)';", re.M),
}


class OriginError(RuntimeError):
    pass


def version_in(source, version_file):
    """The version a release's source names, or an error: never a default."""
    found = VERSION_LINE[version_file].findall(source)
    if len(found) != 1:
        raise OriginError(f"{version_file} names {len(found)} versions, expected one")
    return found[0]


def version_of_tree(tree, version_file=None):
    """The version of an unpacked release. With no file named, the one it has."""
    tree = Path(tree)
    if version_file is None:
        version_file = "202-config/version.php" if (tree / "202-config/version.php").is_file() else "202-config/connect.php"
    path = tree / version_file
    if not path.is_file():
        raise OriginError(f"{path} is not there")
    return version_in(path.read_text(errors="replace"), version_file)


def latest_tag(tags):
    """The newest vN.N.N, compared as numbers: as text v1.9.8 is after v1.9.79."""
    versions = [(tuple(int(n) for n in m.groups()), tag) for tag in tags if (m := TAG.match(tag))]
    if not versions:
        raise OriginError("no release tag (vN.N.N) here; git fetch --tags origin")
    return max(versions)[1]


def git(*args):
    done = subprocess.run(["git", "-C", str(REPO), *args], capture_output=True, text=True)
    if done.returncode != 0:
        raise OriginError(f"git {' '.join(args)}: {done.stderr.strip()}")
    return done.stdout.strip()


def load():
    """Every origin, its ref resolved. One whose source is not here says why in `missing`."""
    origins = json.loads((HERE / "origins.json").read_text())["origins"]
    for origin in origins:
        if "tree_env" in origin:
            tree = os.environ.get(origin["tree_env"], "")
            if not tree:
                origin["missing"] = f"{origin['tree_env']} is not set (this release's source is not public)"
                continue
            origin["tree"] = tree
            listed = os.environ.get(origin["differences_env"], "")
            origin.update(json.loads(Path(listed).read_text()) if listed else {})
            done = subprocess.run(["git", "-C", tree, "rev-parse", "HEAD"], capture_output=True, text=True)
            if done.returncode != 0:
                raise OriginError(f"{tree} is not a git checkout: {done.stderr.strip()}")
            origin["commit"] = done.stdout.strip()
            continue
        if origin["ref"] == "latest-tag":
            origin["ref"] = latest_tag(git("tag", "--list", "v*").split())
            origin["version"] = origin["ref"][1:]
        origin["commit"] = git("rev-parse", "--verify", origin["ref"] + "^{commit}")
    return origins


def changes():
    """The values the upgrade changes on purpose, and what it makes of each (origins.json)."""
    return json.loads((HERE / "origins.json").read_text().replace("{target}", version_of_tree(REPO)))["changes"]
