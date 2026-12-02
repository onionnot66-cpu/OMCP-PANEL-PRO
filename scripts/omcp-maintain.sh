#!/usr/bin/env bash
# Maintenance for the fixed-layout production installation.
set +x
set -Eeuo pipefail
umask 077
export PATH=/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin
fail(){ echo "$*" >&2; exit 1; }
tools_dir=$(cd -- "$(dirname -- "$0")" && pwd -P)
mode=${1:-}; [[ $# -gt 0 ]] && shift
revision='' bundle='' checksum=''
while (($#)); do
 case $1 in
  --revision) (($# >= 2)) || exit 2; revision=$2; shift 2 ;;
  --bundle) (($# >= 2)) || exit 2; bundle=$2; shift 2 ;;
  --bundle-sha256) (($# >= 2)) || exit 2; checksum=$2; shift 2 ;;
  *) fail 'Unknown option.' ;;
 esac
done
case $mode in backup|update|repair) ;; *) fail 'Usage: sudo bash scripts/omcp-maintain.sh backup|repair|update [--revision FULL_SHA --bundle /absolute/release --bundle-sha256 SHA256]' ;; esac
[[ $EUID == 0 && $(ps -p 1 -o comm=) == systemd ]] || fail 'Root and systemd required.'
root=/var/www/omcp-panel
panelhome=/var/lib/omcp-panel
[[ -d $root && ! -L $root && $(stat -c %u "$root") == 0 && -f $root/.env && ! -L $root/.env ]] || fail 'Expected a production installation.'
for tool in php python3 runuser flock rsync git mariadb-dump tar; do command -v "$tool" >/dev/null || fail "Missing $tool"; done
exec 9>/run/lock/omcp-production.lock
flock -n 9 || fail 'Another production operation is running.'
as_panel(){ (cd "$root"; runuser -u omcp-panel -- env -i HOME="$panelhome" USER=omcp-panel PATH="$PATH" LANG=C.UTF-8 "$@"); }
as_panel php -r 'require "vendor/autoload.php";$app=require "bootstrap/app.php";$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();exit(config("database.default")==="mysql" && config("database.connections.mysql.database")==="omcp_panel" && config("database.connections.mysql.host")==="127.0.0.1"?0:1);' || fail 'Unexpected database configuration.'
[[ ! -e $root/storage/framework/down ]] || fail 'Panel already in maintenance. Investigate the previous operation before continuing.'
stage=''
if [[ $mode == update ]]; then
 [[ $revision =~ ^[a-f0-9]{40}$ && $bundle == /* && $checksum =~ ^[a-f0-9]{64}$ ]] || fail 'Update requires an exact source revision and verified release bundle.'
 python3 "$tools_dir/omcp-release.py" verify "$bundle" --revision "$revision" --sha256 "$checksum"
 [[ -z $(git -C "$root" status --porcelain --untracked-files=no) ]] || fail 'Tracked installation files were modified. Preserve and reconcile custom changes first.'
 stage=$(runuser -u omcp-panel -- mktemp -d "$panelhome/.update.XXXXXXXX")
 runuser -u omcp-panel -- git -C "$stage" init -q
 runuser -u omcp-panel -- git -C "$stage" fetch --no-tags --depth 1 https://github.com/onionnot66-cpu/OMCP-PANEL-PRO.git "$revision"
 [[ $(runuser -u omcp-panel -- git -C "$stage" rev-parse FETCH_HEAD) == "$revision" ]]
 runuser -u omcp-panel -- git -C "$stage" checkout --detach FETCH_HEAD
 runuser -u omcp-panel -- env -i HOME="$panelhome" PATH="$PATH" composer --working-dir="$stage" install --no-dev --prefer-dist --no-interaction --no-scripts
 runuser -u omcp-panel -- env -i HOME="$panelhome" PATH="$PATH" composer --working-dir="$stage" check-platform-reqs --no-dev
 assets_sha=$(python3 -c 'import json,sys;print(json.load(open(sys.argv[1]))["files"]["assets.zip"]["sha256"])' "$bundle/release.json")
 python3 "$tools_dir/omcp-assets.py" install "$bundle/assets.zip" "$stage/public/assets" --sha256 "$assets_sha"
 # Install only the relay dependency, without third-party install scripts.
 runuser -u omcp-panel -- env -i HOME="$panelhome" PATH="$PATH" npm install --prefix "$stage/.relay-build" --ignore-scripts --no-audit --no-fund --save-exact ws@8.18.3
 mv "$stage/.relay-build/node_modules" "$stage/node_modules"
 rm -rf -- "$stage/.relay-build"
fi
backup=/var/backups/omcp-panel
[[ ! -L $backup ]] || fail 'Unsafe backup path.'
install -d -o root -g root -m 0700 "$backup"
backup=$(mktemp -d "$backup/$(date -u +%Y%m%dT%H%M%SZ).XXXXXXXX")
trap 'echo "Maintenance interrupted. Inspect the panel and backup at $backup. Maintenance mode is retained after any failure following suspension." >&2' ERR
as_panel php artisan down --retry=60
systemctl stop omcp-panel-scheduler.timer omcp-panel-queue.service omcp-console.service
mariadb-dump --protocol=socket --single-transaction --routines --events --hex-blob omcp_panel > "$backup/database.sql"
tar --exclude='./.git' -czf "$backup/panel.tar.gz" -C "$root" .
cp /etc/omcp-console.env "$backup/console.env"
git -C "$root" rev-parse HEAD > "$backup/revision"
(cd "$backup"; sha256sum database.sql panel.tar.gz console.env revision > SHA256SUMS)
if [[ $mode == update ]]; then
 # Runtime state, configuration and user media stay in place.
 rsync -a --delete --exclude=.env --exclude=storage --exclude=public/branding --exclude=bootstrap/cache "$stage/" "$root/"
 chown -R root:omcp-panel "$root"
 chmod -R g+rX,o-rwx "$root"
 chmod 0711 "$root"
 chmod -R a+rX "$root/public"
 chown -R omcp-panel:omcp-panel "$root/storage" "$root/bootstrap/cache"
 chmod -R u+rwX,go-rwx "$root/storage" "$root/bootstrap/cache"
 chmod 0640 "$root/.env"
 as_panel php artisan optimize:clear
 as_panel php artisan package:discover
 as_panel php artisan migrate --force
fi
if [[ $mode == repair || $mode == update ]]; then
 as_panel composer check-platform-reqs --no-dev
 python3 "$tools_dir/omcp-assets.py" verify "$root/public/assets"
 nginx -t
 php-fpm8.3 -t
 as_panel php artisan config:cache
 as_panel php artisan view:cache
 systemctl reload php8.3-fpm nginx
fi
systemctl start omcp-panel-queue.service omcp-console.service omcp-panel-scheduler.timer
for unit in omcp-panel-queue.service omcp-console.service omcp-panel-scheduler.timer; do systemctl is-active --quiet "$unit"; done
as_panel php artisan up
printf '%s\n' "Maintenance complete. Private backup at $backup"
if [[ -n $stage ]]; then rm -rf -- "$stage"; fi
