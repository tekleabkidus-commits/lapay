#!/usr/bin/env bash
# Starts Lala Pay the way a server runs it (nginx and PHP-FPM, everything prepared) and measures what each request costs.
# For GitHub's machines; see .github/workflows/speed.yml.
set -euo pipefail
cd "$(dirname "$0")/../.."
root=$PWD
export PG_CONTAINER=$1 REDIS_CONTAINER=$2 TRUST_EDGE_PROXY=true DB_PERSISTENT=${DB_PERSISTENT:-true} QUICK=${QUICK-1}

psql -qh 127.0.0.1 -U postgres -c 'ALTER SYSTEM SET max_connections = 300' -c "ALTER SYSTEM SET shared_preload_libraries = 'pg_stat_statements'"
docker restart "$PG_CONTAINER" > /dev/null && until pg_isready -qh 127.0.0.1; do sleep 1; done
psql -qh 127.0.0.1 -U postgres -d lapay -c 'CREATE EXTENSION IF NOT EXISTS pg_stat_statements'
php artisan optimize > /dev/null
php tests/speed/prepare.php "$root/world.json"
psql -qh 127.0.0.1 -U postgres -d lapay -c 'VACUUM ANALYZE'

source tests/speed/serve.sh
php artisan about --only=environment || true
node tests/speed/measure.mjs world.json || { for f in "$run"/*.log storage/logs/*.log; do echo "== $f"; sudo tail -n 40 "$f" | cut -c1-600; done; exit 1; }
