# Trusted native offline tools

For restricted Linux hosts without Docker or Wings, an administrator can
explicitly enable --allow-trusted-native-tools together with
--allow-fleet-worlds and --allow-fleet-advanced-files. This supports the
existing offline world and full-server backup managers, descriptor-based
file browsing/editing and leased 32 MiB binary transfers with the native fleet.
The automatic native local-node installer selects these flags.

Stop the server before using these tools. Native Java, its plugins and the
operator must be trusted: native processes share the connector UID, and
OMCP cannot prove the absence of externally started processes or sandbox
untrusted tenants. Owner runtime grants, SFTP staging/direct service,
version/modpack/plugin automation and container retirement do not gain
native support from this flag. Do not run untrusted customer code.

A separate manual GitHub Actions workflow "OMCP real Minecraft acceptance"
runs the existing real Vanilla download/start/status/save/restart smoke test
on a disposable Ubuntu runner. The workflow requires explicit Minecraft
EULA acceptance for each run and does not run on push. This does not
establish real VPS or production deployment compatibility.
