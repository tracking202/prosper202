#!/usr/bin/env python3
"""Fill the one-click templates in for one published release.

  build/one-click/make.py --version 1.9.83 --sha256 <digest of the release zip> --out <new directory>

The digest is the one GitHub publishes for the release's zip. Publishes nothing.
"""

import argparse
import base64
import gzip
import pathlib
import re
import shutil
import sys

HERE = pathlib.Path(__file__).resolve().parent
REPO = HERE.parent.parent
PLACED = [
    (HERE / "server/setup.sh", "/opt/prosper202-setup/setup.sh", "0755"),
    (HERE / "server/nginx.conf", "/opt/prosper202-setup/nginx.conf", "0644"),
    (REPO / "bin/p202-bootstrap", "/opt/prosper202-setup/p202-bootstrap", "0755"),
    (HERE / "server/finish.sh", "/usr/local/sbin/prosper202-finish", "0755"),
]
# Hetzner refuses more user data than this.
CLOUD_INIT_LIMIT = 32 * 1024


def write_files() -> str:
    lines = []
    for source, path, mode in PLACED:
        packed = base64.b64encode(gzip.compress(source.read_bytes(), mtime=0)).decode()
        lines += [f"  - path: {path}", f'    permissions: "{mode}"', "    encoding: gz+b64", f"    content: {packed}"]
    return "\n".join(lines)


def main() -> int:
    parser = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    for name in ("version", "sha256", "out"):
        parser.add_argument(f"--{name}", required=True)
    args = parser.parse_args()
    if not re.fullmatch(r"\d+\.\d+\.\d+", args.version):
        parser.error("--version is a release's, such as 1.9.83")
    if not re.fullmatch(r"[0-9a-f]{64}", args.sha256):
        parser.error("--sha256 is 64 lowercase hexadecimal characters")
    out = pathlib.Path(args.out)
    out.mkdir(parents=True)

    for name in ("hetzner", "digitalocean", "render", "railway", "docker"):
        for source in sorted((HERE / name).iterdir()):
            text = source.read_text()
            text = text.replace("@FILES@", write_files())
            text = text.replace("@VERSION@", args.version).replace("@SHA256@", args.sha256)
            target = out / name / source.name
            target.parent.mkdir(exist_ok=True)
            target.write_text(text)
            shutil.copymode(source, target)
    (out / "server").mkdir()
    for source, _, _ in PLACED:
        shutil.copy(source, out / "server" / source.name)

    size = (out / "hetzner/cloud-init.yaml").stat().st_size
    if size > CLOUD_INIT_LIMIT:
        print(f"cloud-init.yaml is {size} bytes, over the {CLOUD_INIT_LIMIT} Hetzner takes", file=sys.stderr)
        return 1
    return 0


if __name__ == "__main__":
    sys.exit(main())
