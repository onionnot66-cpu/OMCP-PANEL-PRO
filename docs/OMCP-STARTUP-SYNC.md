# Local node bootstrap and startup manifest synchronization

On a configured panel, run as the panel service user:
```sh
php artisan omcp:node:bootstrap --memory=2048 --disk=8192
```
Use explicit conservative budgets appropriate to the host. This creates a
dedicated non-public loopback node and one-time token, not a Wings service.
It refuses duplicate local nodes rather than rotating credentials.

Enroll a dedicated non-root connector against the HTTPS panel. In the admin
reservation form, port 0 chooses the first available database reservation
port within OMCP_AUTO_PORT_START and OMCP_AUTO_PORT_END (defaults 25565–25664).
It excludes legacy allocation rows; this is not a real-time OS port probe.

Create a private fleet root and run the connector with:
```sh
mkdir -m 700 "$HOME/omcp-fleet"
omcp-connect --runtime native --trusted-fleet-root "$HOME/omcp-fleet" \
  --sync-fleet-manifest --trusted-fleet-memory 2048 \
  --fleet-port-start 25565 --fleet-port-end 25664 --allow-native-provision
```
Native mode is trusted single-operator only; use an isolated rootless engine
for supported multi-server owner controls. The credential file must be outside
the fleet root. The connector accepts no more than 32 entries and validates
port bounds, uniqueness and local memory limits. An empty reservation list is
allowed for initial startup. Restart the connector after changing reservations;
sync is startup-only, not live reconciliation.

For candidate builds, the existing non-root UI installer and connector
installer now accept --revision FULL_COMMIT_SHA. The default remains pinned
to the previously verified revision. Prebuilt UI assets are valid only for
that original pinned revision. Restricted shells still need installed PHP,
Composer, a usable MariaDB/MySQL database and Node/Yarn for custom builds.
A trusted native Java server can run without Docker or systemd; browser-shell
lifetime, public network and resource restrictions remain provider-specific.
