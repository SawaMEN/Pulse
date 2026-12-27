#!/usr/bin/env bash
set -euo pipefail
cd "$(dirname "$0")/.."
if [[ -e .env ]]; then echo '.env already exists; preserving credentials'; exit 0; fi
umask 077
set -o noclobber
sed -e "s/^APP_KEY=.*/APP_KEY=$(openssl rand -hex 32)/" -e "s/^MYSQL_PASSWORD=.*/MYSQL_PASSWORD=$(openssl rand -hex 24)/" -e "s/^MYSQL_ROOT_PASSWORD=.*/MYSQL_ROOT_PASSWORD=$(openssl rand -hex 24)/" .env.example > .env

# Bind mounts override image ownership. Prepare them using the image's actual UID.
echo 'Run docker compose run --rm --no-deps --user root app sh -c "chown -R www-data:www-data uploads storage" before first start.'
