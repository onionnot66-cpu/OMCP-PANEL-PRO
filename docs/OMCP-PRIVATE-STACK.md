# Private no-systemd development stack

The private launcher is intended for a single trusted operator with a Linux
shell, no root, no Docker, no systemd. The provider must allow persistent
processes and the local MariaDB/MySQL database must already be available.
Prepare a fresh test panel using a reviewed commit containing this script:

```bash
bash omcp-ui-test-install.sh --revision "$(git rev-parse HEAD)" --prepare-only
cd "$HOME/omcp-ui-test"
bash scripts/omcp-private-stack.sh --init --memory 2048 --disk 8192 --trusted-native
```

Choose budgets suitable for the host. The first invocation builds the
connector and existing loopback HTTPS test bridge, generates a private local
TLS certificate, starts the PHP development listener on 127.0.0.1:8080,
enrolls the local node, and launches the connector. Restart at the same
revision with `bash scripts/omcp-private-stack.sh --run --trusted-native`.
Do not expose either listener publicly. Use a private SSH local forward to
8443 if available and verify/trust the local certificate only for the test.
The certificate expires in 30 days; no automatic certificate renewal is
provided. If startup fails, inspect the private logs and state before retry.

The panel, connector and native game have the same Linux UID on this restricted
host. Never install untrusted JARs, mods or plugins or give access to other
tenants. It uses the existing development HTTP server and test TLS bridge
with bounded request timeouts; large operations and live console relay are
not production supported. Provider process lifetime and public Minecraft
networking are not established. This is not a security-reviewed deployment.
