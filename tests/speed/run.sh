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

run=$(mktemp -d)
cat > "$run/fpm.conf" <<CONF
[global]
error_log = $run/fpm.log
[www]
user = $(id -un)
group = $(id -gn)
listen = $run/fpm.sock
listen.mode = 0666
pm = static
pm.max_children = ${WORKERS:-24}
env[TRUST_EDGE_PROXY] = true
php_admin_value[opcache.enable] = 1
php_admin_value[opcache.memory_consumption] = 256
php_admin_value[opcache.max_accelerated_files] = 30000
php_admin_value[opcache.validate_timestamps] = 0
php_admin_value[realpath_cache_size] = 4096K
CONF
cat > "$run/nginx.conf" <<CONF
user $(id -un);
worker_processes 1;
pid $run/nginx.pid;
error_log $run/nginx.log;
events { worker_connections 1024; }
http {
  access_log off;
  upstream php { server unix:$run/fpm.sock; keepalive 32; }
  server {
    listen 8080;
    root $root/public;
    location / { try_files \$uri /index.php?\$query_string; }
    location = /index.php { include /etc/nginx/fastcgi_params; fastcgi_param SCRIPT_FILENAME \$document_root/index.php; fastcgi_pass php; fastcgi_keep_conn on; }
  }
}
CONF
chmod 755 "$run"
fpm=$(command -v "php-fpm${PHP}" || ls "/usr/sbin/php-fpm${PHP}")
sudo "$fpm" --fpm-config "$run/fpm.conf" --daemonize
sudo nginx -c "$run/nginx.conf"
curl --retry 20 --retry-all-errors --retry-delay 1 -sf http://127.0.0.1:8080/up > /dev/null || { cat "$run"/*.log; exit 1; }
php artisan about --only=environment || true
node tests/speed/measure.mjs world.json || { sudo tail -50 "$run"/*.log storage/logs/*.log; exit 1; }
