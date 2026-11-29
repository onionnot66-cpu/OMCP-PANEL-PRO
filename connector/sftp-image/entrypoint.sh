#!/bin/sh
set -eu
mkdir -p /run/sshd
chmod 0755 /run/sshd
test -r /omcp-keys/host_key
test -r /omcp-keys/authorized_keys
/usr/sbin/sshd -t -f /etc/ssh/omcp_direct_config
exec /usr/sbin/sshd -D -e -f /etc/ssh/omcp_direct_config
