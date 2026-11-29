# Direct SFTP maintenance candidate

This is direct access to a single existing game directory, not the old
incoming/outgoing staging bridge. It is an opt-in local operator maintenance
tool for a verified rootless Docker/Podman fleet. Stop OMCP Connect and all
its games before opening a session; the connector's existing fleet lock is
held for the duration. Do not use this candidate for untrusted tenants.

Build the dedicated image from a reviewed checkout as the connector account:
```sh
podman build -t omcp-direct-sftp:local connector/sftp-image
podman image inspect --format '{{.Id}}' omcp-direct-sftp:local
```
Use the returned sha256 image ID; replace podman with rootless docker where
appropriate. The base image and package install are not a pinned reproducible
release; review and scan the locally built image before approving it.

Generate a dedicated persistent Ed25519 host key outside the fleet:
```sh
ssh-keygen -t ed25519 -N '' -f "$HOME/.omcp-connect/sftp-host"
chmod 600 "$HOME/.omcp-connect/sftp-host"
ssh-keygen -lf "$HOME/.omcp-connect/sftp-host.pub"
```
Copy the operator's single Ed25519 public key to a separate private (0600)
file outside fleet storage. Start a time-limited session:
```sh
omcp-connect sftp-direct --fleet-root "$HOME/omcp-fleet" \
  --instance INSTANCE_UUID --runtime podman --image sha256:APPROVED_IMAGE_ID \
  --port 2223 --public-key "$HOME/.omcp-connect/sftp-client.pub" \
  --host-key "$HOME/.omcp-connect/sftp-host" --minutes 60
```
Verify the independently generated host key fingerprint in the client.
Connect with `sftp -P 2223 root@127.0.0.1` (root is the UID inside a
rootless container, not host root). Only the selected game directory is
mounted read/write in the SFTP chroot. Shell, password authentication,
forwarding, symlink/hardlink creation and permission changes are blocked.
The service listens on loopback only. Use an independently secured SSH/TCP
forward if remote access is necessary; do not expose arbitrary ports.
Clients that try to preserve metadata may report denied requests.

Stop with Ctrl-C or allow the session to expire. Normal cleanup verifies the
exact session container is absent before clearing its durable guard.
If the host crashes or cleanup fails, inspect and stop the exact
omcp-sftp-INSTANCE container, then rerun the command with --reconcile
(no public or host key flags required) to clear the guard. Never remove the
guard while an SFTP process is active. This tool does not register a
user-facing direct SFTP endpoint in the panel; staging integration is separate.
The image and runtime integration require real rootless VPS smoke testing
before production use. Native mode cannot offer this isolation.
