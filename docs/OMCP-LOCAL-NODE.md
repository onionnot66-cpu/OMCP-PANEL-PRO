# Automatic local trusted native node

On a freshly installed, root-owned Ubuntu 24.04 systemd panel running the
same reviewed revision, run:

```sh
sudo bash /var/www/omcp-panel/scripts/omcp-local-node-install.sh \
  --memory 2048 --disk 8192 --trusted-native
```

Choose budgets appropriate to the actual host; Java overhead, the panel and
database need additional RAM/disk. Install Java 21 for the existing Vanilla
1.21.4 smoke test, and the appropriate Java version for the server release.
Go 1.22+, git and normal HTTPS trust are needed to build/enroll.

The installer refuses existing accounts, service files and local node
records. It builds/tests the exact installed revision under a separate
unprivileged account, creates a non-public local node, pipes a one-time
enrollment token privately, installs a restricted systemd service and
checks an authenticated recent heartbeat. It is not an upgrade or recovery
script. A partial failure can leave an account, node or service; inspect
before retrying. Credential rotation requires explicit admin action.

The production installer also accepts `--revision FULL_COMMIT_SHA
--trusted-native-node --local-node-memory 2048 --local-node-disk 8192` to
run the same bootstrap after the panel services start. Use a reviewed
revision containing this script. The panel still needs valid HTTPS,
prerequisites and an initial administrator. Native Java runs with the
connector's user privileges; server JARs and plugins must be trusted.
This is not a secure untrusted multi-tenant offering. No public IPv4 or
tunnel is automatically provided, and a restricted browser shell without
systemd needs the existing non-root connector/UI installation path.
