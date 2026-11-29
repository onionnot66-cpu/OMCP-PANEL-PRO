# Full server snapshots

The admin World Manager now has full server snapshot actions for stopped
rootless Docker/Podman instances with --allow-fleet-worlds. Snapshot ZIPs and
receipts are stored outside the game mount in .omcp-full-backups-INSTANCE.
Each is limited to 4 GiB of regular file data and 100,000 entries, with three
snapshots retained. Symlinks, hardlinks and special files are refused rather
than silently omitted. Snapshot storage is local, not an off-site backup.

Restore verifies SHA-256, the reservation's software/version/runtime/port and
the archived server.properties. It extracts to a private sibling directory,
moves the original game directory to .omcp-full-rollback-INSTANCE and activates
the restored directory. The original is never automatically removed. Archive
the rollback locally before another restore. If a durable
.omcp-full-restore-pending-INSTANCE marker remains, all instance jobs fail
closed: stop the connector, inspect the original, rollback and staged paths,
reconcile them manually, then remove the marker only after verifying the
correct active directory and reservation. Do not delete the only copy.
The snapshot captures the game directory, not panel database/node credentials,
provider state or external storage. Ensure enough free space before operations.
