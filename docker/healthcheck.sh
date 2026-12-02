#!/bin/sh
set -eu

ROLE="${CONTAINER_ROLE:-app}"

case "$ROLE" in
    app)
        SCRIPT_NAME=/fpm-ping SCRIPT_FILENAME=/fpm-ping REQUEST_METHOD=GET cgi-fcgi -bind -connect 127.0.0.1:9000 | grep -q pong
        ;;
    worker)
        ps -o args | grep -F "artisan queue:work" | grep -v grep >/dev/null
        ;;
    scheduler)
        ps -o args | grep -F "artisan schedule:work" | grep -v grep >/dev/null
        ;;
    *)
        exit 1
        ;;
esac
