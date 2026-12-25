#!/bin/bash
# The app image's command: PHP-FPM and Apache together. When either stops the
# container stops with it, so the host restarts both.
set -u

if ! [[ "${P202_PHP_WORKERS:-}" =~ ^[1-9][0-9]{0,3}$ ]]; then
    echo "prosper202: P202_PHP_WORKERS is \"${P202_PHP_WORKERS:-}\"; set it to a whole number from 1 to 9999, or leave it unset for 150." >&2
    exit 1
fi
# PHP-FPM refuses to start with more spare workers than workers.
least() { [ "$P202_PHP_WORKERS" -lt "$1" ] && echo "$P202_PHP_WORKERS" || echo "$1"; }
P202_PHP_SPARE_MIN=$(least 5)
P202_PHP_SPARE_MAX=$(least 20)
export P202_PHP_SPARE_MIN P202_PHP_SPARE_MAX

# One a stopped container left behind is not this run's.
rm -f /run/prosper202-fpm.sock
php-fpm --nodaemonize --fpm-config /usr/local/etc/prosper202-fpm.conf &
fpm=$!
for _ in $(seq 100); do
    [ -S /run/prosper202-fpm.sock ] && break
    kill -0 "$fpm" 2>/dev/null || break
    sleep 0.1
done
if [ ! -S /run/prosper202-fpm.sock ]; then
    echo "prosper202: PHP-FPM did not start; its message is above." >&2
    exit 1
fi
apache2-foreground &
apache=$!

# docker stop sends the image's STOPSIGNAL (WINCH): requests under way finish.
stopping=
# shellcheck disable=SC2317 # called by the trap
stop() {
    stopping=1
    kill -WINCH "$apache" 2>/dev/null
}
trap stop WINCH TERM INT

ended=0
while :; do
    wait -n -p pid "$fpm" "$apache"
    status=$?
    # An unset pid is wait returning for the signal, not for a process.
    [ -n "${pid:-}" ] && break
done
if [ -z "$stopping" ]; then
    echo "prosper202: $([ "$pid" = "$fpm" ] && echo PHP-FPM || echo Apache) stopped with status $status; stopping the container." >&2
    ended=1
fi
kill -WINCH "$apache" 2>/dev/null
wait "$apache"
kill -QUIT "$fpm" 2>/dev/null
wait "$fpm"
exit "$ended"
