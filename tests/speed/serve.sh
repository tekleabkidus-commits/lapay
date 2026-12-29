#!/usr/bin/env bash
# Serves Lala Pay on port 8080 with nginx and PHP-FPM, as a server does. Used by run.sh and by the load test on GitHub's machines.
set -euo pipefail
root=${root:-$PWD}
run=$(mktemp -d)
cat > "$run/fpm.conf" <<CONF
[global]
error_log = $run/fpm.log
[www]
user = $(id -un)
group = $(id -gn)
listen = $run/fpm.sock
listen.mode = 0666
listen.backlog = 4096
pm = static
pm.max_children = ${WORKERS:-24}
env[TRUST_EDGE_PROXY] = "true"
catch_workers_output = yes
php_admin_flag[log_errors] = on
php_admin_value[error_log] = $run/php.log
php_admin_value[opcache.enable] = 1
php_admin_value[opcache.memory_consumption] = 256
php_admin_value[opcache.max_accelerated_files] = 30000
php_admin_value[opcache.validate_timestamps] = 0
php_admin_value[realpath_cache_size] = 4096K
CONF
cat > "$run/nginx.conf" <<CONF
user $(id -un);
worker_processes 2;
worker_rlimit_nofile 65535;
pid $run/nginx.pid;
error_log $run/nginx.log;
events { worker_connections 16384; }
http {
  access_log off;
  server {
    listen 8080 backlog=4096;
    root $root/public;
    location / { try_files \$uri /index.php?\$query_string; }
    location = /index.php { include /etc/nginx/fastcgi_params; fastcgi_param SCRIPT_FILENAME \$document_root/index.php; fastcgi_pass unix:$run/fpm.sock; }
  }
}
CONF
chmod 755 "$run"
sudo sysctl -qw net.core.somaxconn=4096
fpm=$(command -v "php-fpm${PHP}" || ls "/usr/sbin/php-fpm${PHP}")
sudo "$fpm" --fpm-config "$run/fpm.conf" --daemonize
sudo nginx -c "$run/nginx.conf"
curl --retry 20 --retry-all-errors --retry-delay 1 -sf http://127.0.0.1:8080/up > /dev/null || { cat "$run"/*.log; exit 1; }
