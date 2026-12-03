#!/bin/sh
set -eu

resolver=$(awk '$1 == "nameserver" { print $2; exit }' /etc/resolv.conf)
if [ -z "$resolver" ]; then
    echo "no nameserver found in /etc/resolv.conf" >&2
    exit 1
fi
printf 'resolver %s valid=10s ipv6=off;\n' "$resolver" > /etc/nginx/glue-resolver.conf
exec "$@"
