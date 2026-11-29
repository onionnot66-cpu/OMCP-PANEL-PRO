#!/usr/bin/env bash
# Read-only diagnostic; never installs packages or starts services.
set -euo pipefail
mode="${1:---check}"
case "$mode" in --check|--native|--panel) ;; *) echo "Usage: $0 [--check|--native|--panel]" >&2; exit 2;; esac
[[ $# -le 1 ]] || exit 2
[[ "$(uname -s)" == Linux ]] || { echo "Linux is required"; exit 1; }
printf 'Architecture: %s\n' "$(uname -m)"
printf 'PID 1: %s\n' "$(cat /proc/1/comm 2>/dev/null || echo unknown)"
printf 'User ID: %s (connector must not run as root)\n' "$(id -u)"
awk '/^MemTotal:|^MemAvailable:/{printf "%s %.0f MiB\n",$1,$2/1024}' /proc/meminfo
# cgroup v2 mount and ancestor limits vary by host; report visible limits only.
if [[ -r /sys/fs/cgroup/memory.max ]]; then
  cg="$(awk -F: '$1=="0"{print $3;exit}' /proc/self/cgroup)"
  p="/sys/fs/cgroup${cg%/}"
  [[ -r "$p/memory.max" ]] || p=/sys/fs/cgroup
  while :; do
    if [[ -r "$p/memory.max" ]]; then printf 'Visible cgroup memory.max (%s): %s bytes (max = unlimited)\n' "$p" "$(cat "$p/memory.max")"; fi
    [[ "$p" == /sys/fs/cgroup ]] && break
    p="${p%/*}"
  done
elif [[ -r /sys/fs/cgroup/memory/memory.limit_in_bytes ]]; then
  printf 'Visible cgroup v1 memory limit: %s bytes\n' "$(cat /sys/fs/cgroup/memory/memory.limit_in_bytes)"
else
  echo 'No readable cgroup memory limit at expected locations.'
fi
df -hP "$HOME"
for cmd in git go java php composer node yarn mariadb mysql podman docker systemctl ssh; do
  if command -v "$cmd" >/dev/null 2>&1; then printf '%-12s found\n' "$cmd"; else printf '%-12s missing\n' "$cmd"; fi
done
failed=0
if [[ "$mode" == --native ]]; then
  for cmd in git go java; do command -v "$cmd" >/dev/null || failed=1; done
  [[ "$(id -u)" != 0 ]] || failed=1
  if command -v java >/dev/null; then java -version 2>&1; fi
  echo 'Native runtime is trusted single-operator only; it does not isolate tenants.'
elif [[ "$mode" == --panel ]]; then
  for cmd in git php composer node yarn; do command -v "$cmd" >/dev/null || failed=1; done
  [[ "$(id -u)" != 0 ]] || failed=1
  if command -v php >/dev/null; then php -v; fi
  echo 'Panel UI requires a local MariaDB/MySQL database and sufficient build memory.'
fi
echo 'Installed commands do not prove functional runtimes, open ports, persistence, outbound access or provider permission.'
echo 'This check changes no files and is not a deployment test.'
exit "$failed"
