# Free VPS and restricted-shell candidate

Use a non-root Linux account and a clean checkout of the desired revision.
Run `bash scripts/omcp-vps-preflight.sh --check` for visible memory, cgroup,
disk, PID 1 and command availability; `--native` and `--panel` check basic
prerequisites. No root, Docker or systemd is required for the diagnostic.

## Connector installation

```bash
bash omcp-connect-install.sh --revision "$(git rev-parse HEAD)" --panel https://YOUR-PANEL --node NODE_ID
```

Use the real HTTPS panel URL, registered node ID and short-lived enrollment
token from the admin panel. The installer builds and tests before installing.
See OMCP-STARTUP-SYNC.md for an opt-in startup manifest. Native Java is for
trusted single-operator workloads only; do not advertise tenant isolation.
Restricted providers may suspend processes, block ports or prohibit hosting.

## Private panel and connector without systemd

Prepare a fresh UI test installation from a reviewed newer revision using `--prepare-only`, then run `bash scripts/omcp-private-stack.sh --init --memory 2048 --disk 8192 --trusted-native` inside the installed `~/omcp-ui-test` checkout. It starts a loopback HTTPS proxy and panel, creates/enrolls the local node and starts a trusted native connector. Restart with `--run --trusted-native`. Go, Java, a local empty test MariaDB/MySQL database and system CA bundle are required. See `OMCP-PRIVATE-STACK.md`. This is private development only, not a public Cloud Shell hosting service.

## Private panel UI test

```bash
bash omcp-ui-test-install.sh --revision "$(git rev-parse HEAD)" --check
bash omcp-ui-test-install.sh --revision "$(git rev-parse HEAD)"
```

This requires PHP extensions, Composer, Node 22, Yarn Classic, sufficient
build RAM and an empty dedicated local MySQL/MariaDB test database. No
systemd is required for the loopback PHP development listener, but it is
not a production panel or a full HTTPS connector deployment. The old pinned
prebuilt assets cannot be used for a new revision. Production installer
requirements remain separate.

## Real Minecraft smoke test on a disposable Linux host

Use a non-root account, Go and Java 21, outbound access to Mojang's
download service and enough free memory for a 1 GiB Java heap plus overhead.
Read the Minecraft EULA at https://www.minecraft.net/eula first. If you
accept it for this temporary test, run:

```bash
cd connector
OMCP_TEST_ACCEPT_MINECRAFT_EULA=yes go test -tags minecraft_e2e -run '^TestVanillaWorldRestart$' -v -timeout 15m .
```

The existing integration test downloads Vanilla 1.21.4 into a temporary
directory, binds loopback only, checks the Minecraft status handshake,
saves the world, restarts, verifies the world persists and stops the JVM.
This tests native game creation, not full panel deployment or public routing.
For production acceptance separately verify HTTPS enrollment, admin-created
server, real allocations, provider tunnel connectivity, backup restoration,
SFTP authentication and cross-server isolation on the target VPS.
