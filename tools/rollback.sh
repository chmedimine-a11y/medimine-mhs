#!/bin/sh
set -eu
current=/docker/mhs/default.conf
release=/docker/mhs-wordpress/tools/live_gateway.conf
backup=/root/mhs-wordpress-rollback-20261117/default.conf
test -s "$backup"
if ! cmp -s "$current" "$release"; then
    echo 'Gateway changed after WordPress deployment; review before rollback.' >&2
    exit 1
fi
cat "$backup" > "$current"
if ! docker exec mhs-web-1 nginx -t; then
    cat "$release" > "$current"
    docker exec mhs-web-1 nginx -t
    exit 1
fi
docker exec mhs-web-1 nginx -s reload
echo 'Previous MHS application route restored. Both databases and WordPress files were retained.'
