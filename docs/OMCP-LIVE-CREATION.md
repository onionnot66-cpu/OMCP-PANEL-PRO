# Admin live server creation

Use an enrolled, dedicated connector with --sync-fleet-manifest and
--allow-native-provision. New UUIDs are authorized from the authenticated
panel manifest when an install, modpack install/stage or status job arrives.
The connector verifies the reservation's UUID, port, memory, runtime and
local limits, and probes the new port. The probe does not reserve the socket.
The old static manifest path remains supported.

The admin creation form can reserve a server and queue its Minecraft install
in one transaction if the connector advertises live authorization and
provisioning. Explicit EULA acceptance is required. Installation is
asynchronous and does not start a server until an administrator requests it.
Reservation changes and removals are not applied live; resources of previously
loaded servers stay reserved until local reconciliation and restart.
Native mode is trusted single-operator only.

Enrollment now exits after saving the private credential rather than starting
a control-only foreground service. Start the connector with explicit runtime
flags after successful enrollment.
