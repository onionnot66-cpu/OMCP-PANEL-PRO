#!/usr/bin/env bash
# Fresh single-host Ubuntu 24.04 deployment candidate. Review before running.
set +x
set -Eeuo pipefail
umask 077
export PATH=/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin
revision="$(git -C "$(dirname -- "$0")" rev-parse HEAD 2>/dev/null || true)"
repo=https://github.com/onionnot66-cpu/OMCP-PANEL-PRO.git
root=/var/www/omcp-panel
home=/var/lib/omcp-panel
account=omcp-panel
db=omcp_panel
dbuser=omcp_panel
pool=/etc/php/8.3/fpm/pool.d/omcp-panel.conf
site=/etc/nginx/sites-available/omcp-panel.conf
enabled=/etc/nginx/sites-enabled/omcp-panel.conf
units=/etc/systemd/system
relayEnv=/etc/omcp-console.env
bundle='' bundle_sha='' create_admin=0
mode='' domain='' cert='' key='' custom_revision='' local_memory='' local_disk='' trusted_native=0
fail(){ printf '%s\n' "$*" >&2; exit 1; }
usage(){ echo 'Usage: sudo bash install-omcp-production.sh --check|--install --domain panel.example.com --cert /absolute/fullchain.pem --key /absolute/privkey.pem [--revision FULL_SHA] [--bundle /absolute/release --bundle-sha256 SHA256] [--create-admin] [--trusted-native-node --local-node-memory MIB --local-node-disk MIB]'  >&2; exit 2; }
while (($#)); do
 case "$1" in
  --check|--install) [[ -z $mode ]] || usage; mode=$1; shift ;;
  --bundle) (($# >= 2)) || usage; bundle=$2; shift 2 ;;
  --bundle-sha256) (($# >= 2)) || usage; bundle_sha=$2; shift 2 ;;
  --create-admin) create_admin=1; shift ;;
  --revision) (($# >= 2)) || usage; [[ -z $custom_revision && $2 =~ ^[a-f0-9]{40}$ ]] || usage; revision=$2; custom_revision=1; shift 2 ;;
  --trusted-native-node) [[ $trusted_native == 0 ]] || usage; trusted_native=1; shift ;;
  --local-node-memory) (($# >= 2)) || usage; [[ -z $local_memory && $2 =~ ^[1-9][0-9]{2,6}$ ]] || usage; local_memory=$2; shift 2 ;;
  --local-node-disk) (($# >= 2)) || usage; [[ -z $local_disk && $2 =~ ^[1-9][0-9]{2,9}$ ]] || usage; local_disk=$2; shift 2 ;;
  --domain) (($# >= 2)) || usage; [[ -z $domain ]] || usage; domain=$2; shift 2 ;;
  --cert) (($# >= 2)) || usage; [[ -z $cert ]] || usage; cert=$2; shift 2 ;;
  --key) (($# >= 2)) || usage; [[ -z $key ]] || usage; key=$2; shift 2 ;;
  *) usage ;;
 esac
done
[[ $revision =~ ^[a-f0-9]{40}$ ]] || fail "Run from a Git checkout or provide --revision FULL_SHA."
[[ -n $mode && $domain =~ ^[a-z0-9][a-z0-9.-]{1,251}[a-z0-9]$ && $domain == *.* && $domain != *..* ]] || usage
if [[ $trusted_native == 1 ]]; then
 [[ -n $custom_revision && -n $local_memory && -n $local_disk ]] || fail "Automatic native node setup requires an explicit revision and both budgets."
 ((local_memory >= 128 && local_memory <= 1048576 && local_disk >= 512 && local_disk <= 1073741824)) || fail "Invalid local node budgets."
 for cmd in java; do command -v "$cmd" >/dev/null || fail "Missing native prerequisite: $cmd"; done
else
 [[ -z $local_memory && -z $local_disk ]] || usage
fi
for p in "$cert" "$key"; do
 [[ $p =~ ^/[A-Za-z0-9_./+-]+$ && -f $p && -r $p ]] || fail "Use readable absolute certificate/key paths without whitespace."
done
[[ $EUID == 0 ]] || fail "Root is required for this fresh systemd deployment."
exec 9>/run/lock/omcp-production.lock
flock -n 9 || fail "Another production operation is running."
[[ -r /etc/os-release ]] || fail "Ubuntu 24.04 required."
# This is root-owned operating-system metadata, not external input.
. /etc/os-release
[[ $ID == ubuntu && $VERSION_ID == 24.04 ]] || fail "Only Ubuntu 24.04 is supported by this deployment candidate."
[[ $(ps -p 1 -o comm=) == systemd ]] || fail "Systemd required. Use the separate private UI test installer on restricted containers."
for cmd in git php composer node npm python3 flock nginx openssl systemctl runuser useradd mysql php-fpm8.3 ss curl; do
 command -v "$cmd" >/dev/null || fail "Missing prerequisite: $cmd (see docs/OMCP-PRODUCTION-INSTALL.md)"
done
php -r '$bad=PHP_VERSION_ID<80300 || PHP_VERSION_ID>=80400;foreach(["pdo_mysql","mbstring","posix","zip","openssl","curl","xml","dom","fileinfo","ctype","tokenizer","bcmath"] as $e){if(!extension_loaded($e)){fwrite(STDERR,"Missing PHP extension: $e\n");$bad=true;}}exit($bad?1:0);' || fail "PHP 8.3 and required extensions missing."
node -e 'if(Number(process.versions.node.split(".")[0])!==22)process.exit(1)' || fail "Node 22 required."
if [[ -n $bundle ]]; then
 [[ $bundle == /* && -d $bundle && $bundle_sha =~ ^[a-f0-9]{64}$ ]] || fail 'Use an absolute bundle directory and manifest SHA-256.'
 python3 "$(dirname -- "$0")/scripts/omcp-release.py" verify "$bundle" --revision "$revision" --sha256 "$bundle_sha"
else
 [[ -z $bundle_sha ]] || usage
 [[ $(yarn --version) == 1.* ]] || fail "Yarn Classic required for source builds."
 if [[ $trusted_native == 1 ]]; then command -v go >/dev/null || fail 'Go required for connector source builds.'; fi
fi
php -r 'if(!filter_var($argv[1],FILTER_VALIDATE_DOMAIN,FILTER_FLAG_HOSTNAME))exit(1);' "$domain" || fail "Invalid domain."
openssl x509 -in "$cert" -checkend 86400 -noout >/dev/null || fail "TLS certificate expired or expires within one day."
openssl x509 -in "$cert" -noout -checkhost "$domain" | grep -Fq 'does match certificate' || fail "TLS certificate does not cover domain."
[[ $(openssl x509 -in "$cert" -pubkey -noout | sha256sum) == $(openssl pkey -in "$key" -pubout -passin pass: | sha256sum) ]] || fail "TLS key does not match certificate."
for p in "$root" "$home" "$pool" "$site" "$enabled" "$relayEnv" "$units/omcp-panel-queue.service" "$units/omcp-panel-scheduler.service" "$units/omcp-panel-scheduler.timer" "$units/omcp-console.service"; do
 [[ ! -e $p && ! -L $p ]] || fail "Existing resource: $p. No overwrite or upgrade supported."
done
getent passwd "$account" >/dev/null && fail "Service account already exists."
getent group "$account" >/dev/null && fail "Service group already exists."
getent passwd www-data >/dev/null || fail "Nginx www-data account required."
for path in /var/www /var/lib /etc/nginx/sites-available /etc/nginx/sites-enabled /etc/php/8.3/fpm/pool.d "$units"; do
 [[ -d $path && ! -L $path && $(stat -c %u "$path") == 0 ]] || fail "Missing or unsafe system path: $path"
 perm=$(stat -c %a "$path"); (( (8#$perm & 0022) == 0 )) || fail "System path writable by non-root: $path"
done
if ss -H -ltn 'sport = :8766 or sport = :8087' | grep -q .; then fail "Local console ports 8766/8087 already used."; fi
nginx -t
php-fpm8.3 -t
# Refuse a conflicting exact hostname in existing enabled Nginx config.
if nginx -T 2>/dev/null | awk -v target="$domain" '$1=="server_name"{for(i=2;i<=NF;i++){gsub(/;/,"",$i);if($i==target)found=1}}END{exit !found}'; then fail "Domain already configured in Nginx."; fi
existing=$(mysql --protocol=socket --batch --skip-column-names -e "SELECT (SELECT COUNT(*) FROM information_schema.SCHEMATA WHERE SCHEMA_NAME='omcp_panel')+(SELECT COUNT(*) FROM mysql.user WHERE User='omcp_panel');") || fail "Local MariaDB/MySQL root socket required."
[[ $existing == 0 ]] || fail "Database or database user already exists."
echo "Preflight passed. Pinned application: $revision"
[[ $mode == --install ]] || exit 0
trap 'echo "Installation failed; new resources may remain. Do not rerun or delete blindly. Review the preceding error and docs." >&2' ERR

useradd --system --user-group --create-home --home-dir "$home" --shell /usr/sbin/nologin "$account"
chmod 0700 "$home"
install -d -o "$account" -g "$account" -m 0700 "$root"
as_panel(){ runuser -u "$account" -- env -i HOME="$home" USER="$account" PATH="$PATH" LANG=C.UTF-8 "$@"; }
as_panel git -C "$root" init -q
as_panel git -C "$root" fetch --depth 1 --no-tags "$repo" "$revision"
[[ $(as_panel git -C "$root" rev-parse FETCH_HEAD) == "$revision" ]]
as_panel git -C "$root" checkout --detach FETCH_HEAD
cd "$root"
if [[ $trusted_native == 1 ]]; then test -f scripts/omcp-local-node-install.sh || fail 'Selected revision does not contain automatic local node setup.'; fi
for p in storage/framework/cache/data storage/framework/sessions storage/framework/views storage/logs bootstrap/cache; do install -d -o "$account" -g "$account" -m 0700 "$p"; done
dbpass=$(openssl rand -hex 32)
appkey=$(php -r 'echo "base64:".base64_encode(random_bytes(32));')
salt=$(openssl rand -hex 24)
pushsecret=$(openssl rand -hex 32)
mysql --protocol=socket --batch <<SQL
CREATE DATABASE omcp_panel CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER 'omcp_panel'@'127.0.0.1' IDENTIFIED BY '$dbpass';
GRANT ALL PRIVILEGES ON omcp_panel.* TO 'omcp_panel'@'127.0.0.1';
SQL
cat > .env <<ENV
APP_NAME=OMCP
APP_ENV=production
APP_DEBUG=false
APP_KEY=$appkey
APP_THEME=pterodactyl
APP_URL=https://$domain
APP_ENVIRONMENT_ONLY=true
APP_TIMEZONE=UTC
APP_LOCALE=en
HASHIDS_SALT=$salt
LOG_CHANNEL=daily
LOG_LEVEL=warning
DB_CONNECTION=mysql
DB_HOST=127.0.0.1
DB_PORT=3306
DB_DATABASE=$db
DB_USERNAME=$dbuser
DB_PASSWORD=$dbpass
CACHE_DRIVER=file
CACHE_STORE=file
SESSION_DRIVER=file
SESSION_SECURE_COOKIE=true
SESSION_ENCRYPT=true
QUEUE_CONNECTION=database
DB_QUEUE=standard
MAIL_MAILER=array
MAIL_FROM_ADDRESS=no-reply@$domain
MAIL_FROM_NAME=OMCP
RECAPTCHA_ENABLED=false
PTERODACTYL_TELEMETRY_ENABLED=false
OMCP_CONSOLE_PUSH_SECRET=$pushsecret
OMCP_CONSOLE_PORT=8766
OMCP_CONNECTOR_REVISION=$revision
ENV
chown "$account:$account" .env
chmod 0600 .env
cat > "$relayEnv" <<ENV
OMCP_CONSOLE_ORIGIN=https://$domain
OMCP_CONSOLE_UPSTREAM=http://127.0.0.1:8087
OMCP_CONSOLE_PORT=8766
OMCP_CONSOLE_PUSH_SECRET=$pushsecret
ENV
chmod 0600 "$relayEnv"
unset dbpass appkey salt pushsecret
as_panel composer install --no-dev --prefer-dist --no-interaction --no-scripts
as_panel composer check-platform-reqs --no-dev
as_panel php artisan package:discover --ansi
if [[ -n $bundle ]]; then
 # Copy only validated regular files to the private deployment account.
 install -d -o "$account" -g "$account" -m 0700 "$home/release"
 for file in "$bundle"/*; do [[ -f $file && ! -L $file ]] || fail 'Unexpected release entry.'; install -o "$account" -g "$account" -m 0600 "$file" "$home/release/"; done
 as_panel python3 scripts/omcp-release.py verify "$home/release" --revision "$revision" --sha256 "$bundle_sha"
 assets_sha=$(python3 -c 'import json,sys;print(json.load(open(sys.argv[1]))["files"]["assets.zip"]["sha256"])' "$home/release/release.json")
 as_panel python3 scripts/omcp-assets.py install "$home/release/assets.zip" public/assets --sha256 "$assets_sha"
 # The console needs only ws, not the frontend build dependency tree.
 as_panel npm install --prefix "$home/relay" --ignore-scripts --no-audit --no-fund --save-exact ws@8.18.3
else
 as_panel yarn install --frozen-lockfile --non-interactive
 as_panel env NODE_OPTIONS=--max-old-space-size=3072 yarn build:production
fi
test -s public/assets/manifest.json
as_panel php -r 'require "vendor/autoload.php";$app=require "bootstrap/app.php";$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();if(config("database.default")!=="mysql"||config("database.connections.mysql.host")!=="127.0.0.1"||config("database.connections.mysql.database")!=="omcp_panel")exit(1);if(DB::select("SHOW TABLES"))exit(1);' || fail "Unexpected effective database or nonempty database."
as_panel php artisan migrate --seed --force
as_panel php artisan route:list --path=api/omcp/v1
# Runtime code is root-owned. The panel account can only modify state dirs.
chown -R root:"$account" "$root"
chmod -R g+rX,o-rwx "$root"
chmod 0711 "$root"
chmod -R a+rX "$root/public"
chown -R "$account:$account" "$root/storage" "$root/bootstrap/cache"
chmod -R u+rwX,go-rwx "$root/storage" "$root/bootstrap/cache"
chmod 0640 "$root/.env"
cat > "$pool" <<POOL
[omcp-panel]
user = $account
group = $account
listen = /run/php/omcp-panel.sock
listen.owner = www-data
listen.group = www-data
listen.mode = 0660
pm = ondemand
pm.max_children = 6
pm.process_idle_timeout = 15s
pm.max_requests = 500
clear_env = yes
security.limit_extensions = .php
php_admin_flag[display_errors] = off
php_admin_value[upload_max_filesize] = 64M
php_admin_value[post_max_size] = 68M
php_admin_value[max_execution_time] = 180
POOL
# Common safe PHP route. Only index.php is executable. The internal relay
# upstream is loopback-only and marks requests HTTPS for secure sessions.
cat > "$site" <<NGINX
server {
    listen 443 ssl;
    server_name $domain;
    root $root/public;
    index index.php;
    ssl_certificate $cert;
    ssl_certificate_key $key;
    ssl_protocols TLSv1.2 TLSv1.3;
    client_max_body_size 68m;
    add_header X-Content-Type-Options nosniff always;
    location /omcp-console-ws/ {
        proxy_pass http://127.0.0.1:8766;
        proxy_http_version 1.1;
        proxy_set_header Upgrade \$http_upgrade;
        proxy_set_header Connection "upgrade";
        proxy_set_header Host \$host;
        proxy_read_timeout 90s;
        proxy_buffering off;
    }
    location / { try_files \$uri \$uri/ /index.php?\$query_string; }
    location = /index.php {
        include fastcgi_params;
        fastcgi_param SCRIPT_FILENAME $root/public/index.php;
        fastcgi_param HTTPS on;
        fastcgi_pass unix:/run/php/omcp-panel.sock;
        fastcgi_read_timeout 180s;
    }
    location ~ \\.php$ { return 404; }
    location ~ /\\. { deny all; }
}
server {
    listen 80;
    server_name $domain;
    return 301 https://$domain\$request_uri;
}
server {
    listen 127.0.0.1:8087;
    server_name $domain;
    root $root/public;
    location / { try_files \$uri /index.php?\$query_string; }
    location = /index.php {
        include fastcgi_params;
        fastcgi_param SCRIPT_FILENAME $root/public/index.php;
        fastcgi_param HTTPS on;
        fastcgi_pass unix:/run/php/omcp-panel.sock;
        fastcgi_read_timeout 10s;
    }
    location ~ \\.php$ { return 404; }
    location ~ /\\. { deny all; }
}
NGINX
chmod 0644 "$site" "$pool"
ln -s "$site" "$enabled"
nodebin=$(command -v node)
cat > "$units/omcp-panel-queue.service" <<UNIT
[Unit]
Description=OMCP Panel queue
After=network.target
[Service]
User=$account
Group=$account
WorkingDirectory=$root
ExecStart=/usr/bin/php artisan queue:work database --queue=high,standard,low --sleep=3 --tries=3 --timeout=60
Restart=on-failure
NoNewPrivileges=true
PrivateTmp=true
UMask=0077
[Install]
WantedBy=multi-user.target
UNIT
cat > "$units/omcp-panel-scheduler.service" <<UNIT
[Unit]
Description=OMCP Panel scheduler
[Service]
Type=oneshot
User=$account
Group=$account
WorkingDirectory=$root
ExecStart=/usr/bin/php artisan schedule:run
NoNewPrivileges=true
PrivateTmp=true
UMask=0077
UNIT
cat > "$units/omcp-panel-scheduler.timer" <<UNIT
[Unit]
Description=Run OMCP Panel scheduler each minute
[Timer]
OnCalendar=minutely
Persistent=true
[Install]
WantedBy=timers.target
UNIT
cat > "$units/omcp-console.service" <<UNIT
[Unit]
Description=OMCP WebSocket relay
After=network.target
[Service]
User=$account
Group=$account
WorkingDirectory=$root
EnvironmentFile=$relayEnv
Environment=NODE_PATH=$home/relay/node_modules
ExecStart=$nodebin $root/scripts/omcp-console-relay.cjs
Restart=on-failure
NoNewPrivileges=true
PrivateTmp=true
UMask=0077
[Install]
WantedBy=multi-user.target
UNIT
chmod 0644 "$units/omcp-panel-queue.service" "$units/omcp-panel-scheduler.service" "$units/omcp-panel-scheduler.timer" "$units/omcp-console.service"
nginx -t
php-fpm8.3 -t
systemctl daemon-reload
systemctl enable --now php8.3-fpm nginx
systemctl reload php8.3-fpm nginx
systemctl enable --now omcp-panel-queue.service omcp-panel-scheduler.timer omcp-console.service
for service in php8.3-fpm nginx omcp-panel-queue.service omcp-panel-scheduler.timer omcp-console.service; do
 systemctl is-active --quiet "$service" || fail "Service failed: $service"
done
printf '\nOMCP candidate installed at https://%s\n' "$domain"
if [[ $create_admin == 1 ]]; then as_panel php artisan p:user:make --admin=1 </dev/tty; fi
echo "Create an administrator privately: cd $root && sudo -u $account php artisan p:user:make --admin=1"
echo "Configure SMTP (currently disabled), backups, firewall and TLS renewal before real use."
if [[ $trusted_native == 1 ]]; then
 node_args=(--memory "$local_memory" --disk "$local_disk" --trusted-native)
 if [[ -n $bundle ]]; then node_args+=(--bundle "$home/release" --bundle-sha256 "$bundle_sha"); fi
 bash "$root/scripts/omcp-local-node-install.sh" "${node_args[@]}"
else
 echo "Connector enrollment and trusted fleet configuration are separate. No Docker or Wings installed."
fi
