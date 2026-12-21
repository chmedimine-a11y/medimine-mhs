#!/bin/sh
set -eu
cd /docker/mhs-wordpress
test -s .backup.env
umask 077
mkdir -p /root/mhs-wordpress-backups
chmod 700 /root/mhs-wordpress-backups
backup_dir=$(mktemp -d /root/mhs-wordpress-backups/snapshot-XXXXXXXX)
case "$backup_dir" in /root/mhs-wordpress-backups/snapshot-*) ;; *) exit 1 ;; esac
cleanup() { rm -f -- "$backup_dir/database.sql" "$backup_dir/archive.tar.gz"; }
trap cleanup EXIT
docker exec mhswp-db-1 sh -c 'MYSQL_PWD="$MARIADB_ROOT_PASSWORD" exec mariadb-dump -u root --single-transaction --routines --events --databases mhswp' > "$backup_dir/database.sql"
docker run --rm --network none --volumes-from mhswp-wordpress-1:ro \
  -v "$backup_dir:/backup" --entrypoint tar mhs-wordpress:1.0.0 \
  -czf /backup/archive.tar.gz -C /backup database.sql -C /var mhs-private -C /var/www/html wp-content
docker run --rm --network none --env-file .env --env-file .backup.env \
  -v /docker/mhs-wordpress/tools:/tools:ro -v "$backup_dir:/backup" \
  --entrypoint php mhs-wordpress:1.0.0 /tools/encrypt_backup.php /backup/archive.tar.gz /backup/mhs-wordpress.tar.gz.enc > "$backup_dir/manifest.json"
chmod 600 "$backup_dir/mhs-wordpress.tar.gz.enc" "$backup_dir/manifest.json"
printf 'Verified encrypted LOCAL snapshot: %s\n' "$backup_dir"
printf 'Off-server destination, independent key recovery and restore rehearsal remain required.\n'
