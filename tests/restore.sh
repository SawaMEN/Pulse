#!/usr/bin/env bash
# Run only on an isolated CI stack. Existing databases are never overwritten.
set -euo pipefail
db="pulse_check_${RANDOM}_${RANDOM}"
query() {
    docker compose exec -T db sh -c 'MYSQL_PWD="$MYSQL_PASSWORD" exec mysql -u"$MYSQL_USER" -N "$@"' sh "$@"
}
root_query() {
    docker compose exec -T db sh -c 'MYSQL_PWD="$MYSQL_ROOT_PASSWORD" exec mysql -uroot -N "$@"' sh "$@"
}
root_query -e "CREATE DATABASE $db"
trap 'root_query -e "DROP DATABASE $db"' EXIT
docker compose exec -T app sh -c 'gzip -dc "$(ls -t storage/backups/pulse_*.sql.gz | head -1)"' | root_query "$db"
for table in users posts likes messages group_members; do
    count=$(query pulse_social -e "SELECT COUNT(*) FROM $table")
    [[ "$count" -gt 0 && "$count" == "$(root_query "$db" -e "SELECT COUNT(*) FROM $table")" ]]
done
