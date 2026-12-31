#!/bin/bash
# The scheduled jobs, for a container that runs the whole site (P202_ONE_CONTAINER=1).
# Compose files run them in containers of their own instead.
cd "$1" || exit 1
# The jobs read tables that are there once the owner has an account.
until php bin/p202-install verify --cron-wait=0 --json 2>/dev/null | grep -q '"installed": *true'; do
    sleep 30
done
last_hourly=0
while true; do
    for job in index attribution-worker attribution-exports sync-worker app-installs; do
        php "202-cronjobs/$job.php" >/dev/null || echo "cron: $job failed" >&2
    done
    now=$(date +%s)
    if [ $((now - last_hourly)) -ge 3600 ]; then
        php 202-cronjobs/app-retention.php >/dev/null || echo "cron: app-retention failed" >&2
        last_hourly=$now
    fi
    sleep 60
done
