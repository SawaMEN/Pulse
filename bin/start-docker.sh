#!/usr/bin/env bash
set -euo pipefail
cd "$(dirname "$0")/.."
bash bin/init-env.sh
if grep -qx REALTIME_DRIVER=centrifugo .env; then export COMPOSE_PROFILES=realtime; elif grep -qx CACHE_DRIVER=redis .env; then export COMPOSE_PROFILES=cache; fi
docker compose build app worker scheduler
docker compose run --rm --no-deps --user root app sh -ec 'mkdir -p uploads/avatars uploads/posts uploads/stories uploads/chat uploads/videos uploads/voice uploads/groups storage/cache storage/backups; chown -R www-data:www-data uploads storage'
docker compose up -d db
docker compose run --rm app php bin/migrate.php
docker compose run --rm app php bin/migrate-2fa.php --apply
docker compose up -d
docker compose exec -T web nginx -t
for attempt in {1..30}; do
    if docker compose exec -T web wget -qO- http://127.0.0.1/health.php; then exit 0; fi
    sleep 2
done
echo "Pulse health check failed" >&2
exit 1
