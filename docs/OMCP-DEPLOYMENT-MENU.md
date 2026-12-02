# OMCP deployment management

Run the menu from a reviewed checkout with `bash omcp-menu.sh`. Production operations need root. Private installation and standalone connector operations need a dedicated non-root account.

The production menu currently supports Ubuntu 24.04 with systemd. Its dependency action installs PHP 8.3, Composer, MariaDB, Nginx, Java 21, Go, Certbot, and Node 22 when required. Node archives are checked against the official HTTPS distribution checksums. An existing conflicting installation is preserved. Ubuntu 22.04 and Debian production installation remain pending.

Certificate setup uses interactive Certbot with the Nginx authenticator. Domain DNS and external HTTP challenge reachability must already work. Review the ACME terms when prompted. Configure and validate certificate renewal with an Nginx reload before public deployment.

## Release bundles

Run the **OMCP deployment bundle** workflow on the exact revision you intend to install. The artifact includes frontend assets, Linux AMD64/ARM64 connector binaries, the private HTTPS proxy, and `release.json`. Obtain the SHA-256 in `release.sha256` from that trusted workflow. Extract the artifact into a local directory and supply its absolute path and manifest checksum to the installer. Checksums provide integrity against the trusted manifest. They require a trusted source for that manifest checksum.

The bundle revision must match the source checkout selected for installation. Frontend compilation is skipped and only the WebSocket relay dependency is installed on the production host. PHP dependencies still require Composer. The private setup requires an existing local MySQL/MariaDB database and PHP dependencies, but can skip Node, Yarn, Go and all frontend/connector compilation when given a bundle.

```sh
sudo bash omcp-menu.sh
```

Choose dependency preparation and certificate setup as needed, then panel-only or panel-plus-local-node installation. The latter asks for resource budgets and trusted native authorization. The first administrator is created at a hidden password prompt. Minecraft EULA acceptance remains a separate server installation action.

For the private Free VPS development flow, use a non-root shell and choose option 4. The panel uses loopback HTTPS. Provider persistence, available resources and public game routing require independent validation. Native games run under the private panel's OS account and are restricted to trusted operators.

## Production maintenance

From a reviewed new checkout, after building its matching bundle:

```sh
sudo bash scripts/omcp-maintain.sh update --revision FULL_COMMIT_SHA --bundle /absolute/release --bundle-sha256 MANIFEST_SHA256
sudo bash scripts/omcp-maintain.sh backup
sudo bash scripts/omcp-maintain.sh repair
```

Update stages Composer dependencies and frontend assets before the maintenance window. It preserves `.env`, `storage`, `public/branding`, and runtime cache directories, applies migrations, verifies assets, and restarts panel services. It refuses modified tracked installation files. The local connector requires a separately reviewed upgrade because its process and game lifecycle need coordination. Updates do not change its pinned enrollment revision automatically.

Backups contain the panel files, database dump, console environment, revision and checksums under a private `/var/backups/omcp-panel` directory. They contain secrets and need private off-host storage. They exclude connector game worlds and external databases. Backup and repair briefly pause the panel queue, scheduler and console. An error after suspension leaves maintenance enabled for investigation. Review the stored backup and failure before resuming service. Automatic database rollback, interactive restore, resumable initial installation and uninstall are pending.

## Verification

Shell parsing and bundle regression tests were executed during development. Production installation, ACME issuance/renewal, update failure recovery, database restoration, Free VPS runtime and release artifact consumption require disposable-host acceptance testing. This implementation remains a deployment candidate.
