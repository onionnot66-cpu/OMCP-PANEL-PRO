#!/usr/bin/env bash
# Interactive front door to the existing installers and maintenance commands.
set +x
set -Eeuo pipefail
umask 077
root=$(cd -- "$(dirname -- "$0")" && pwd -P)
cd "$root"
fail(){ echo "$*" >&2; exit 1; }
revision=$(git rev-parse HEAD)
[[ $revision =~ ^[a-f0-9]{40}$ ]] || fail 'Run the menu from a reviewed Git checkout.'
if [[ ${1:-} == --help ]]; then
 echo 'Usage: bash omcp-menu.sh [--diagnostics]'
 echo 'Interactive installation, private stack, connector updates and service management.'
 exit 0
fi
if [[ ${1:-} == --diagnostics ]]; then exec bash scripts/omcp-vps-preflight.sh --check; fi
[[ $# == 0 && -t 0 ]] || fail 'Interactive terminal required. Use --help or --diagnostics.'
ask(){ read -r -p "$2 " "$1"; }
confirm(){ local answer; ask answer "$1 [type YES]"; [[ $answer == YES ]]; }
release_args=()
release_options(){
 release_args=()
 ask bundle 'Release bundle directory (absolute, blank for source build):'
 if [[ -n $bundle ]]; then
  ask checksum 'Trusted release.json SHA-256:'
  python3 scripts/omcp-release.py verify "$bundle" --revision "$revision" --sha256 "$checksum"
  release_args=(--bundle "$bundle" --bundle-sha256 "$checksum")
 fi
}
production(){
 [[ $EUID == 0 ]] || fail 'Run the production menu with sudo.'
 ask domain 'Panel domain:'
 ask cert 'TLS full-chain certificate path:'
 ask key 'TLS private key path:'
 release_options
 node_args=()
 if [[ $1 == combined ]]; then
  bash scripts/omcp-vps-preflight.sh --check
  ask memory 'RAM budget for game servers in MiB (leave RAM for panel and OS):'
  ask disk 'Disk budget for game servers in MiB:'
  confirm 'Authorize trusted native execution for this operator-owned node?' || return
  node_args=(--trusted-native-node --local-node-memory "$memory" --local-node-disk "$disk")
 fi
 args=(--domain "$domain" --cert "$cert" --key "$key" --revision "$revision" "${release_args[@]}" "${node_args[@]}")
 bash install-omcp-production.sh --check "${args[@]}"
 confirm 'Install a new OMCP Panel with these settings?' || return
 bash install-omcp-production.sh --install --create-admin "${args[@]}"
}
while true; do
 printf '\nOMCP Panel management\n1 Install production panel\n2 Install production panel and trusted local node\n3 Prepare Ubuntu 24.04 dependencies\n4 Install private Free VPS development stack\n5 Enroll remote connector\n6 Update standalone connector\n7 Manage production services\n8 Configure HTTPS certificate\n9 Host diagnostics\n10 Back up production panel\n11 Update production panel\n12 Repair production services and caches\n0 Exit\n'
 ask choice 'Select an action:'
 case $choice in
  1) production panel ;;
  2) production combined ;;
  3) confirm 'Install system packages and start MariaDB, PHP-FPM and Nginx?' && bash scripts/omcp-dependencies.sh --install ;;
  4)
   [[ $EUID != 0 ]] || fail 'Use a dedicated non-root account for the private stack.'
   release_options
   confirm 'Prepare a private test panel using an existing local database?' || continue
   bash omcp-ui-test-install.sh --revision "$revision" --prepare-only "${release_args[@]}"
   ask memory 'Game RAM budget in MiB:'; ask disk 'Game disk budget in MiB:'
   confirm 'Authorize trusted native execution with the same OS user as the private panel?' || continue
   bash "$HOME/omcp-ui-test/scripts/omcp-private-stack.sh" --init --memory "$memory" --disk "$disk" --trusted-native "${release_args[@]}"
   ;;
  5) ask origin 'HTTPS panel origin:'; ask node 'Node ID:'; bash omcp-connect-install.sh --revision "$revision" --panel "$origin" --node "$node" ;;
  6) confirm 'Upgrade the stopped standalone connector to this checkout revision?' && bash omcp-connect-install.sh --revision "$revision" --upgrade ;;
  7)
   [[ $EUID == 0 ]] || fail 'Root required to manage production services.'
   ask service 'Service (panel-queue, panel-scheduler.timer, console, connect):'
   case $service in panel-queue) unit=omcp-panel-queue.service ;; panel-scheduler.timer) unit=omcp-panel-scheduler.timer ;; console) unit=omcp-console.service ;; connect) unit=omcp-connect.service ;; *) echo 'Unknown service'; continue ;; esac
   ask action 'Action (status, restart, stop, start, logs):'
   case $action in status) systemctl status "$unit" --no-pager || true ;; logs) journalctl -u "$unit" -n 80 --no-pager ;; start|stop|restart) confirm "Run $action for $unit?" && systemctl "$action" "$unit" ;; *) echo 'Unknown action' ;; esac
   ;;
  8)
   [[ $EUID == 0 ]] || fail 'Root required for system TLS configuration.'
   ask domain 'Public panel domain pointing to this host:'
   [[ $domain =~ ^[a-z0-9][a-z0-9.-]+[a-z0-9]$ && $domain == *.* && $domain != *..* ]] || fail 'Invalid domain.'
   command -v certbot >/dev/null || fail 'Install dependencies first.'
   certbot certonly --nginx -d "$domain"
   echo 'Configure certificate renewal with an Nginx reload before public deployment.'
   ;;
  9) bash scripts/omcp-vps-preflight.sh --check ;;
  10) bash scripts/omcp-maintain.sh backup ;;
  11)
   release_options
   [[ ${#release_args[@]} -gt 0 ]] || fail 'Production update requires a release bundle.'
   confirm 'Back up and update the production panel to this checkout revision?' || continue
   bash scripts/omcp-maintain.sh update --revision "$revision" "${release_args[@]}"
   ;;
  12) confirm 'Back up the panel and rebuild caches with a brief maintenance window?' && bash scripts/omcp-maintain.sh repair ;;
  0) exit 0 ;;
  *) echo 'Select a listed action.' ;;
 esac
done
