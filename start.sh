#!/usr/bin/env bash
#
# One command from a clean checkout to a running Prosper202 with the database
# step already wired — no .env editing, no manual config file.
#
#   ./start.sh
#
set -euo pipefail
cd "$(dirname "$0")"

if ! command -v docker >/dev/null 2>&1; then
    echo "Error: Docker is not installed. See the README 'From source' track for" >&2
    echo "the non-Docker install.sh path, or the 'Download & Upload' track." >&2
    exit 1
fi

# Generate a 32-char hex secret from whatever's available. openssl isn't
# guaranteed to be installed, and under `set -o pipefail` a `tr </dev/urandom |
# head` pipe would fail (head closes early -> SIGPIPE), so read a fixed number of
# bytes with head first, then format.
gen_secret() {
    if command -v openssl >/dev/null 2>&1; then
        openssl rand -hex 16
    elif [ -r /dev/urandom ]; then
        head -c 16 /dev/urandom | od -An -tx1 | tr -d ' \n'
    else
        echo "Error: need 'openssl' or a readable /dev/urandom to generate a DB password." >&2
        exit 1
    fi
}

# Generate .env with a random DB password on first run. The password is baked
# into the database volume on first start, so we never overwrite an existing one.
if [ ! -f .env ]; then
    echo "Creating .env with a generated database password..."
    # Create it 0600 BEFORE writing: this file holds the MySQL root password and
    # the default umask would otherwise leave it world-readable (0644). install.sh
    # already does this for the .env it writes; both paths must match.
    (umask 077; : > .env)
    {
        echo "MYSQL_ROOT_PASSWORD=$(gen_secret)"
        echo "APP_ENV=development"
    } > .env
    chmod 600 .env 2>/dev/null || true
fi

docker compose up -d --build

cat <<'EOF'

Prosper202 is starting up at http://localhost:8000

The database is ready. Create the first account with the link the web
container printed; nobody without it can claim this install:

EOF
# The link is printed once the container's dependencies are installed, which
# takes a minute or two on the first run.
for _ in $(seq 1 60); do
    link=$(docker compose logs --no-log-prefix web 2>/dev/null | grep -o '/202-config/claim\.php#code=[A-Za-z0-9_-]*' | tail -1 || true)
    [ -n "$link" ] && break
    if docker compose logs web 2>/dev/null | grep -q 'resuming normal operations'; then break; fi
    sleep 5
done
if [ -n "${link:-}" ]; then
    echo "  http://localhost:8000$link"
else
    echo "  docker compose logs web | grep claim.php"
    echo "  (no link there means this install already has its account: sign in)"
fi
