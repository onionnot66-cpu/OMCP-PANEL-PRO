#!/usr/bin/env bash
# Explicit system preparation for the supported production installer.
set +x
set -Eeuo pipefail
umask 077
export PATH=/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin
fail(){ echo "$*" >&2; exit 1; }
[[ ${1:-} == --install && $# == 1 && $EUID == 0 ]] || fail 'Usage: sudo bash scripts/omcp-dependencies.sh --install'
. /etc/os-release
[[ $ID == ubuntu && $VERSION_ID == 24.04 ]] || fail 'Automatic package setup currently supports Ubuntu 24.04.'
[[ $(ps -p 1 -o comm=) == systemd ]] || fail 'Systemd required for production dependency setup.'
exec 9>/run/lock/omcp-dependencies.lock
flock -n 9 || fail 'Another dependency setup is running.'
apt-get update
apt-get install -y --no-install-recommends ca-certificates curl git rsync unzip xz-utils python3 \
 php8.3-cli php8.3-fpm php8.3-mysql php8.3-mbstring php8.3-zip php8.3-curl php8.3-xml php8.3-bcmath \
 composer mariadb-server nginx openssl openjdk-21-jre-headless golang-go certbot python3-certbot-nginx
# Resolve a current Node 22 release from the official distribution index.
# Use an isolated version directory so existing system binaries are preserved.
if ! command -v node >/dev/null || ! node -e 'process.exit(Number(process.versions.node.split(".")[0])===22?0:1)'; then
 case $(uname -m) in x86_64) arch=x64 ;; aarch64) arch=arm64 ;; *) fail 'Unsupported Node architecture.' ;; esac
 tmp=$(mktemp -d)
 trap 'rm -rf -- "$tmp"' EXIT
 curl --proto '=https' --fail --silent --show-error --max-time 60 https://nodejs.org/dist/index.json -o "$tmp/index.json"
 version=$(python3 -c 'import json,re,sys;print(next(x["version"] for x in json.load(open(sys.argv[1])) if re.fullmatch(r"v22\.[0-9]+\.[0-9]+",x["version"])))' "$tmp/index.json")
 filename="node-$version-linux-$arch.tar.xz"
 curl --proto '=https' --fail --silent --show-error --max-time 180 "https://nodejs.org/dist/$version/$filename" -o "$tmp/$filename"
 curl --proto '=https' --fail --silent --show-error --max-time 60 "https://nodejs.org/dist/$version/SHASUMS256.txt" -o "$tmp/checksums"
 awk -v file="$filename" '$2==file{print}' "$tmp/checksums" > "$tmp/selected"
 [[ $(wc -l < "$tmp/selected") == 1 ]] || fail 'Node checksum unavailable.'
 (cd "$tmp"; sha256sum -c selected)
 dest="/opt/omcp-node-$version-$arch"
 [[ ! -e $dest && ! -L $dest ]] || fail 'Node target already exists. Review previous installation.'
 mkdir -m 0755 "$dest"
 tar -xJf "$tmp/$filename" --strip-components=1 --no-same-owner -C "$dest"
 chmod -R a+rX "$dest"
 for name in node npm npx corepack; do
  [[ ! -e /usr/local/bin/$name && ! -L /usr/local/bin/$name ]] || fail "Existing /usr/local/bin/$name preserved. Add $dest/bin to your service PATH."
 done
 for name in node npm npx corepack; do ln -s "$dest/bin/$name" "/usr/local/bin/$name"; done
fi
if ! command -v yarn >/dev/null; then npm install --global --ignore-scripts --no-audit --no-fund yarn@1.22.22; fi
systemctl enable --now mariadb php8.3-fpm nginx
echo 'Dependencies installed. Run the production installer preflight before deploying.'
