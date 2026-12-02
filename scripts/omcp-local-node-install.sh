#!/usr/bin/env bash
# Dedicated single-host trusted native connector bootstrap for installed OMCP.
set +x
set -Eeuo pipefail
umask 077
export PATH=/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin
fail(){ printf '%s\n' "$*" >&2; exit 1; }
usage(){ fail 'Usage: sudo bash scripts/omcp-local-node-install.sh --memory MIB --disk MIB --trusted-native'; }
bundle='' bundle_sha=''
memory='' disk='' trusted=0
while (($#)); do
 case "$1" in
  --bundle) (($# >= 2)) || usage; bundle=$2; shift 2 ;;
  --bundle-sha256) (($# >= 2)) || usage; bundle_sha=$2; shift 2 ;;
  --memory) (($# >= 2)) || usage; [[ -z $memory && $2 =~ ^[1-9][0-9]{2,6}$ ]] || usage; memory=$2; shift 2 ;;
  --disk) (($# >= 2)) || usage; [[ -z $disk && $2 =~ ^[1-9][0-9]{2,9}$ ]] || usage; disk=$2; shift 2 ;;
  --trusted-native) [[ $trusted == 0 ]] || usage; trusted=1; shift ;;
  *) usage ;;
 esac
done
[[ $trusted == 1 && -n $memory && -n $disk ]] || usage
(( memory >= 128 && memory <= 1048576 && disk >= 512 && disk <= 1073741824 )) || fail 'Invalid node budgets.'
[[ $EUID == 0 && $(ps -p 1 -o comm=) == systemd ]] || fail 'Root and systemd required for this service bootstrap.'
for cmd in git java php curl systemctl runuser useradd install; do command -v "$cmd" >/dev/null || fail "Missing dependency: $cmd"; done
panel=/var/www/omcp-panel
panelhome=/var/lib/omcp-panel
account=omcp-connect
home=/var/lib/omcp-connect
bin=/usr/local/lib/omcp-connect
unit=/etc/systemd/system/omcp-connect.service
repo=https://github.com/onionnot66-cpu/OMCP-PANEL-PRO.git
[[ -d $panel && ! -L $panel && $(stat -c %u "$panel") == 0 && -f $panel/artisan && -f $panel/.env ]] || fail 'Expected root-owned installed OMCP panel.'
for p in "$home" "$bin" "$unit"; do [[ ! -e $p && ! -L $p ]] || fail "Existing resource: $p. Do not overwrite."; done
getent passwd "$account" >/dev/null && fail 'Connector account already exists.'
getent group "$account" >/dev/null && fail 'Connector group already exists.'
revision=$(git -C "$panel" rev-parse HEAD)
[[ $revision =~ ^[a-f0-9]{40}$ ]] || fail 'Cannot identify installed application revision.'
as_panel(){ (cd "$panel"; runuser -u omcp-panel -- env -i HOME="$panelhome" USER=omcp-panel PATH="$PATH" LANG=C.UTF-8 "$@"); }
settings=$(as_panel php -r '
require "vendor/autoload.php";$app=require "bootstrap/app.php";
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
echo rtrim((string)config("app.url"),"/")," ",(int)config("omcp.auto_port_start")," ",(int)config("omcp.auto_port_end");
')
read -r origin first last <<< "$settings"
[[ $origin =~ ^https://[a-z0-9][a-z0-9.-]{1,251}[a-z0-9]$ && $first =~ ^[0-9]{4,5}$ && $last =~ ^[0-9]{4,5}$ ]] || fail 'Expected HTTPS panel origin and valid local port range.'
((first >= 1024 && last <= 65535 && last >= first)) || fail 'Invalid port range.'
# Never send enrollment credentials to an unverified endpoint.
curl --proto '=https' --noproxy '*' --max-time 15 -fsS -o /dev/null "$origin/" || fail 'HTTPS panel is not reachable with normal certificate verification.'
trap 'echo "Node setup failed; new resources may remain. Inspect the service and node record. Do not delete or rotate blindly." >&2' ERR
useradd --system --user-group --create-home --home-dir "$home" --shell /usr/sbin/nologin "$account"
chmod 0700 "$home"
as_connector(){ runuser -u "$account" -- env -i HOME="$home" USER="$account" PATH="$PATH" LANG=C.UTF-8 "$@"; }
as_connector mkdir -m 700 "$home/fleet" "$home/.omcp-connect"
install -d -m 0755 -o root -g root "$bin"
if [[ -n $bundle ]]; then
 python3 "$panel/scripts/omcp-release.py" verify "$bundle" --revision "$revision" --sha256 "$bundle_sha"
 case $(uname -m) in x86_64) arch=amd64 ;; aarch64) arch=arm64 ;; *) fail 'Unsupported binary architecture.' ;; esac
 install -m 0755 -o root -g root "$bundle/omcp-connect-linux-$arch" "$bin/omcp-connect"
else
 [[ -z $bundle_sha ]] || usage
 command -v go >/dev/null || fail 'Go required for source build.'
build=$(as_connector mktemp -d "$home/.build.XXXXXXXX")
trap 'rm -rf -- "$build"' EXIT
as_connector git -C "$build" init -q
as_connector git -C "$build" fetch --depth 1 --no-tags "$repo" "$revision"
[[ $(as_connector git -C "$build" rev-parse FETCH_HEAD) == "$revision" ]]
as_connector git -C "$build" checkout --detach FETCH_HEAD
as_connector env GOTOOLCHAIN=local GOPROXY=off GOSUMDB=off CGO_ENABLED=0 go -C "$build/connector" test ./...
as_connector env GOTOOLCHAIN=local GOPROXY=off GOSUMDB=off CGO_ENABLED=0 go -C "$build/connector" build -trimpath -o "$build/omcp-connect" .
install -m 0755 -o root -g root "$build/omcp-connect" "$bin/omcp-connect"
fi
# JSON receipt stays in shell memory, never arguments, a file or stdout.
receipt=$(as_panel php artisan omcp:node:bootstrap --memory="$memory" --disk="$disk" --json --no-interaction --no-ansi)
node=$(printf '%s' "$receipt" | php -r '$r=json_decode(stream_get_contents(STDIN),true,512,JSON_THROW_ON_ERROR);if(!is_int($r["node_id"])||$r["node_id"]<1)exit(1);echo $r["node_id"];')
token=$(printf '%s' "$receipt" | php -r '$r=json_decode(stream_get_contents(STDIN),true,512,JSON_THROW_ON_ERROR);if(!is_string($r["token"])||!preg_match("/^[a-f0-9]{64}$/D",$r["token"]))exit(1);echo $r["token"];')
unset receipt
printf '%s\n' "$token" | as_connector "$bin/omcp-connect" --enroll --panel "$origin" --node "$node"
unset token
[[ -f $home/.omcp-connect/config.json && ! -L $home/.omcp-connect/config.json ]] || fail 'Enrollment credential not saved.'
cat > "$unit" <<UNIT
[Unit]
Description=OMCP Connect trusted native local node
Wants=network-online.target
After=network-online.target nginx.service php8.3-fpm.service
[Service]
Type=simple
User=$account
Group=$account
WorkingDirectory=$home
Environment=HOME=$home
ExecStart=$bin/omcp-connect --runtime native --trusted-fleet-root $home/fleet --sync-fleet-manifest --trusted-fleet-memory $memory --fleet-port-start $first --fleet-port-end $last --allow-native-provision --allow-native-console --allow-fleet-files --allow-trusted-native-tools --allow-fleet-advanced-files --allow-fleet-worlds
Restart=on-failure
RestartSec=5
KillMode=mixed
TimeoutStopSec=300
NoNewPrivileges=true
PrivateTmp=true
ProtectSystem=strict
ProtectHome=true
ReadWritePaths=$home
ProtectKernelTunables=true
ProtectKernelModules=true
ProtectControlGroups=true
UMask=0077
[Install]
WantedBy=multi-user.target
UNIT
chmod 0644 "$unit"
systemctl daemon-reload
systemctl enable --now omcp-connect.service
# A running PID is not proof of successful enrollment/heartbeat.
online=0
for attempt in {1..15}; do
 if as_panel php -r '
require "vendor/autoload.php";$app=require "bootstrap/app.php";$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$r=DB::table("omcp_connections")->where("node_id",(int)$argv[1])->first();
$c=json_decode($r->capabilities??"{}",true);
exit($r && $r->last_seen_at && \Illuminate\Support\Carbon::parse($r->last_seen_at)->gt(now()->subSeconds(30)) && !empty($c["fleet_live_manifest"]) && ($c["runtime"]??null)==="native" ? 0:1);
' "$node"; then online=1; break; fi
 sleep 2
done
[[ $online == 1 ]] || fail 'Service installed but no verified native heartbeat; inspect journalctl -u omcp-connect.'
echo "OMCP local node $node enrolled and online. Use Admin > Nodes > OMCP Instances to create your first server."
echo 'Trusted native only: no tenant isolation or public tunnel is implied. Configure firewall and routing separately.'
