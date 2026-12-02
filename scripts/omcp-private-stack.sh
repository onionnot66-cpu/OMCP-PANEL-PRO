#!/usr/bin/env bash
# Loopback-only private development stack for a dedicated test database.
# Same Linux UID for game and panel: trusted local operator only.
set +x
set -Eeuo pipefail
umask 077
fail(){ printf '%s\n' "$*" >&2; exit 1; }
usage(){ fail 'Usage: bash scripts/omcp-private-stack.sh --init --memory MIB --disk MIB --trusted-native | --run --trusted-native'; }
bundle='' bundle_sha=''
mode='' memory='' disk='' trusted=0
while (($#)); do
 case "$1" in
  --bundle) (($# >= 2)) || usage; bundle=$2; shift 2 ;;
  --bundle-sha256) (($# >= 2)) || usage; bundle_sha=$2; shift 2 ;;
  --init|--run) [[ -z $mode ]] || usage; mode=$1; shift ;;
  --trusted-native) [[ $trusted == 0 ]] || usage; trusted=1; shift ;;
  --memory) (($# >= 2)) || usage; [[ -z $memory && $2 =~ ^[1-9][0-9]{2,6}$ ]] || usage; memory=$2; shift 2 ;;
  --disk) (($# >= 2)) || usage; [[ -z $disk && $2 =~ ^[1-9][0-9]{2,9}$ ]] || usage; disk=$2; shift 2 ;;
  *) usage ;;
 esac
done
[[ $trusted == 1 && -n $mode && $EUID != 0 && $(uname -s) == Linux ]] || usage
for cmd in php git java openssl curl python3 flock; do command -v "$cmd" >/dev/null || fail "Missing $cmd"; done
root="$(cd -- "$(dirname -- "$0")/.." && pwd -P)"
cd "$root"
[[ -f .env && ! -L .env && -f vendor/autoload.php && -f public/assets/manifest.json && ! -f bootstrap/cache/config.php ]] || fail 'Prepare a fresh private test panel first; cached configuration is unsupported.'
export APP_URL=https://127.0.0.1:8443 TRUSTED_PROXIES=127.0.0.1 SESSION_SECURE_COOKIE=true
export APP_ENV=local APP_DEBUG=false
php -r '
require "vendor/autoload.php";$app=require "bootstrap/app.php";$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
exit(config("database.default")==="mysql" && config("database.connections.mysql.host")==="127.0.0.1" && preg_match("/^omcp_test_[a-zA-Z0-9_]+$/D",(string)config("database.connections.mysql.database")) && config("app.url")==="https://127.0.0.1:8443" ? 0:1);
' || fail 'Only an existing private omcp_test_* loopback database and HTTPS origin are permitted.'
state="$HOME/.omcp-private-stack"
revision="$(git rev-parse HEAD)"
[[ $revision =~ ^[a-f0-9]{40}$ ]] || fail 'Expected a reviewed Git checkout.'
if [[ -n $bundle ]]; then
 [[ $mode == --init && $bundle == /* ]] || usage
 python3 scripts/omcp-release.py verify "$bundle" --revision "$revision" --sha256 "$bundle_sha"
elif [[ -n $bundle_sha ]]; then usage; fi
if [[ $mode == --init && -z $bundle ]]; then command -v go >/dev/null || fail 'Provide a release bundle or install Go.'; fi
if [[ $mode == --init ]]; then
 [[ -n $memory && -n $disk ]] || usage
 ((memory >= 128 && memory <= 1048576 && disk >= 512 && disk <= 1073741824)) || fail 'Invalid budgets.'
 [[ ! -e $state && ! -L $state ]] || fail 'Private stack state exists. Use --run after a successful init; reconcile any failed init manually.'
 mkdir -m 700 "$state"
else
 [[ -z $memory && -z $disk && -d $state && ! -L $state && -f $state/ready && ! -L $state/ready ]] || usage
 read -r saved_revision memory disk < "$state/ready"
 [[ $saved_revision == "$revision" && $memory =~ ^[1-9][0-9]{2,6}$ && $disk =~ ^[1-9][0-9]{2,9}$ ]] || fail 'Private stack revision or budgets differ; do not overwrite its state.'
fi
[[ $(stat -c %u "$state") == "$UID" && $(stat -c %a "$state") == 700 ]] || fail 'Private stack state must belong to the current account and have mode 0700.'
exec 9>"$state/lock"
flock -n 9 || fail 'Private stack already running.'
# Reject existing listeners before starting; this is a probe, not a permanent reservation.
python3 - <<'PY'
import socket
sockets=[]
try:
    for p in (8080,8443):
        s=socket.socket();s.bind(("127.0.0.1",p));sockets.append(s)
finally:
    for s in sockets:s.close()
PY
if [[ $mode == --init ]]; then
 mkdir -m 700 "$state/fleet" "$state/connector-home"
 if [[ -n $bundle ]]; then
  case $(uname -m) in x86_64) arch=amd64 ;; aarch64) arch=arm64 ;; *) fail "Unsupported architecture." ;; esac
  install -m 0700 "$bundle/omcp-connect-linux-$arch" "$state/connector"
  install -m 0700 "$bundle/omcp-private-proxy-linux-$arch" "$state/proxy"
 else
 GOTOOLCHAIN=local GOPROXY=off GOSUMDB=off CGO_ENABLED=0 go -C connector build -trimpath -o "$state/connector" .
 GOTOOLCHAIN=local GOPROXY=off GOSUMDB=off CGO_ENABLED=0 go build -trimpath -o "$state/proxy" tests/Smoke/https_proxy.go
 fi
 openssl req -x509 -newkey rsa:2048 -nodes -days 30 -subj '/CN=OMCP Private Stack' \
   -addext 'subjectAltName=IP:127.0.0.1' -addext 'basicConstraints=critical,CA:TRUE' \
   -keyout "$state/key.pem" -out "$state/cert.pem" >/dev/null 2>&1
 [[ -r /etc/ssl/certs/ca-certificates.crt ]] || fail 'System CA bundle required.'
 cat /etc/ssl/certs/ca-certificates.crt "$state/cert.pem" > "$state/ca-bundle.pem"
fi
for p in connector proxy cert.pem key.pem ca-bundle.pem; do [[ -f $state/$p && ! -L $state/$p ]] || fail "Missing private stack file: $p"; done
openssl x509 -in "$state/cert.pem" -checkend 3600 -noout >/dev/null || fail 'Local certificate expires soon; renew/reconcile private test TLS before continuing.'
panel_pid='' proxy_pid='' connector_pid=''
cleanup(){
 trap - EXIT INT TERM
 if [[ -n $connector_pid ]]; then kill "$connector_pid" 2>/dev/null || true; wait "$connector_pid" 2>/dev/null || true; fi
 if [[ -n $proxy_pid ]]; then kill "$proxy_pid" 2>/dev/null || true; wait "$proxy_pid" 2>/dev/null || true; fi
 if [[ -n $panel_pid ]]; then kill "$panel_pid" 2>/dev/null || true; wait "$panel_pid" 2>/dev/null || true; fi
}
trap cleanup EXIT
trap 'exit 130' INT
trap 'exit 143' TERM
php artisan serve --host=127.0.0.1 --port=8080 --tries=1 >"$state/panel.log" 2>&1 9>&- &
panel_pid=$!
"$state/proxy" "$state/cert.pem" "$state/key.pem" >"$state/proxy.log" 2>&1 9>&- &
proxy_pid=$!
curl --noproxy '*' --cacert "$state/cert.pem" --retry 15 --retry-connrefused --retry-delay 1 --max-time 5 -fsS https://127.0.0.1:8443/auth/login -o /dev/null || fail 'Private HTTPS login page unavailable.'
run_connector(){ HOME="$state/connector-home" SSL_CERT_FILE="$state/ca-bundle.pem" "$state/connector" "$@"; }
if [[ $mode == --init ]]; then
 receipt=$(php artisan omcp:node:bootstrap --memory="$memory" --disk="$disk" --json --no-interaction --no-ansi)
 node=$(printf '%s' "$receipt" | php -r '$r=json_decode(stream_get_contents(STDIN),true,512,JSON_THROW_ON_ERROR);if(!is_int($r["node_id"])||$r["node_id"]<1)exit(1);echo $r["node_id"];')
 token=$(printf '%s' "$receipt" | php -r '$r=json_decode(stream_get_contents(STDIN),true,512,JSON_THROW_ON_ERROR);if(!is_string($r["token"])||!preg_match("/^[a-f0-9]{64}$/D",$r["token"]))exit(1);echo $r["token"];')
 unset receipt
 printf '%s\n' "$token" | run_connector --enroll --panel https://127.0.0.1:8443 --node "$node"
 unset token
 printf '%s %s %s\n' "$revision" "$memory" "$disk" > "$state/ready"
fi
# Use the fixed default allocation range; fail if the test DB config differs.
php -r '
require "vendor/autoload.php";$app=require "bootstrap/app.php";$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
exit((int)config("omcp.auto_port_start")===25565 && (int)config("omcp.auto_port_end")===25664 ? 0:1);
' || fail 'This private launcher requires the default port reservation range.'
HOME="$state/connector-home" SSL_CERT_FILE="$state/ca-bundle.pem" "$state/connector" \
 --runtime native --trusted-fleet-root "$state/fleet" --sync-fleet-manifest \
 --trusted-fleet-memory "$memory" --allow-native-provision --allow-native-console \
 --allow-fleet-files --allow-trusted-native-tools --allow-fleet-advanced-files --allow-fleet-worlds \
 >"$state/connector.log" 2>&1 9>&- &
connector_pid=$!
echo 'Private stack launched. Check Admin > Nodes for the local node heartbeat before creating a server.'
echo 'Panel: https://127.0.0.1:8443 (loopback only; private SSH port forward for remote access).'
echo "Local TLS certificate: $state/cert.pem; verify its fingerprint and trust it only for this private test."
openssl x509 -in "$state/cert.pem" -noout -fingerprint -sha256
echo "Private logs: $state/{panel,proxy,connector}.log"
echo 'Ctrl-C stops the stack. This is not production or untrusted tenant hosting.'
wait -n "$panel_pid" "$proxy_pid" "$connector_pid"
