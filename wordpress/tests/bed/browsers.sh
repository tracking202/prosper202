#!/usr/bin/env bash
# Firefox and WebKit (Safari's engine, as it is on Linux) for the capture-*.js tests: browsers.sh up|down [PORT]
# They come in Playwright's own image, in the version installed here, and see the stores by their own addresses. Then:
#   P202_BROWSER=firefox P202_BROWSER_SERVER=ws://127.0.0.1:3900/ node tests/e2e/capture-plain.js STORE PORT
set -euo pipefail
port=${2:-3900} name=${P202_BROWSERS_NAME:-p202bed-browsers}
case "${1:-}" in
  up)
    package=$(node -p "require.resolve('$(npm root -g)/playwright/package.json')")
    version=$(node -p "require('$package').version") modules=$(dirname "$(dirname "$package")")
    docker run -d --init --name "$name" --network host --ipc=host --memory 2500m --add-host partner.example:127.0.0.1 \
      -v "$modules:/pw/node_modules:ro" "mcr.microsoft.com/playwright:v$version-noble" \
      node /pw/node_modules/playwright/cli.js run-server --port "$port" --host 127.0.0.1 >/dev/null
    for _ in $(seq 30); do docker logs "$name" 2>&1 | grep -q Listening && { echo "ws://127.0.0.1:$port/"; exit 0; }; sleep 1; done
    docker logs "$name" >&2; docker rm -f "$name" >/dev/null; exit 1 ;;
  down) docker rm -f "$name" >/dev/null ;;
  *) sed -n '2,4p' "$0" >&2; exit 2 ;;
esac
