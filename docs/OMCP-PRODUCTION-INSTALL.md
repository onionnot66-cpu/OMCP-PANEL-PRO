# Fresh production deployment candidate

This installer is for a dedicated Ubuntu 24.04 systemd VPS, not Cloud Shell or rootless hosted containers. It is pinned to a previously green application revision. The deployment itself is not production-certified. Use a disposable VM first. Existing files, service account, database, database user, domain and listener conflicts are refused; there is no in-place upgrade or automatic rollback. A failed install may leave newly created resources.

Prerequisites: root access; a public domain pointing to this VPS; a valid existing certificate and private key for that domain (renewal is your responsibility); Nginx, local running MariaDB/MySQL with root socket access and TCP loopback, PHP 8.3 CLI/FPM with mysql, mbstring, zip, xml, curl and bcmath extensions, Composer, Git, OpenSSL, Node 22 and Yarn Classic. Install prerequisites from trusted distribution/vendor sources. At least 4 GiB available build memory is recommended; the frontend build is not a low-memory container deployment. The script does not change firewall rules or install a container engine.

Inspect the script first. Run:

```bash
sudo bash install-omcp-production.sh --check --domain panel.example.com --cert /etc/letsencrypt/live/panel.example.com/fullchain.pem --key /etc/letsencrypt/live/panel.example.com/privkey.pem
sudo bash install-omcp-production.sh --install --domain panel.example.com --cert /etc/letsencrypt/live/panel.example.com/fullchain.pem --key /etc/letsencrypt/live/panel.example.com/privkey.pem
```

The script creates a dedicated service account, restricted DB account and fresh DB, builds from pinned source, creates private secrets, runs migrations, installs a separate PHP-FPM pool, HTTPS Nginx vhost, queue worker, scheduler timer and loopback console relay. It does not run remote build code as root. The app source is root-owned after installation and only state directories are writable by the panel account. Create the first administrator using the printed command. Mail is disabled until you configure a real SMTP service, so password reset delivery does not work yet. Configure TLS renewal, off-host backups, SSH/firewall policies, monitoring and secure credentials before real use. Do not expose an unfinished installation.

The separate OMCP Connect installer enrolls a non-root node using a one-time token. Configure locally authorized fleet manifests and runtime flags; the installer does not automatically create a node or grant trusted owner controls. Native mode remains optional without Docker/Wings. Existing legacy Wings features are not automatically migrated.

No live public deployment, load test or security audit is implied by CI. Use private UI testing on limited free environments where systemd/root are unavailable.

## Automatic local node candidate

A fresh production installation can additionally create and enroll a trusted native local node and install its systemd service. Supply an explicitly reviewed commit containing `scripts/omcp-local-node-install.sh`, `--trusted-native-node --local-node-memory MIB --local-node-disk MIB`. Go and Java must already be installed. Node creation is non-public and outbound HTTPS; no Docker or Wings is installed. Only trusted administrators/workloads may use this native mode. Resource budgets are not hard per-tenant isolation. The standalone node script can also be run after installing a matching newer panel. See `OMCP-LOCAL-NODE.md`.

## Verified application pin

The initial deployment candidate is pinned to `892557174dcf71d1c61b175ca8b212b83a1ee8ae`, with green [panel CI](https://github.com/onionnot66-cpu/OMCP-PANEL-PRO/actions/runs/46292211493) and [connector CI](https://github.com/onionnot66-cpu/OMCP-PANEL-PRO/actions/runs/46292211499). The private UI installer and connector installer use the same application revision. Newer SFTP archive exchange changes on main are excluded until the final combined panel checks pass. The deployment script has syntax/argument checks, not a completed HTTPS VM deployment test. The already pinned application can show an older enrollment script URL; use the updated connector installer from the repository for this release rather than an older generated command.
