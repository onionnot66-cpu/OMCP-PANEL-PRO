# OMCP package API 1

Administrators import ZIPs in Settings → Marketplace. Configure the PHP ZIP and Sodium extensions. Set `OMCP_MARKETPLACE_KEYS` to a JSON object mapping each publisher ID to its base64 Ed25519 public key in the panel's private environment and refresh the Laravel configuration cache. An empty trust store rejects imports. Keep signing keys offline.

A ZIP contains precisely three regular files at its root. The compressed upload limit is 128 KiB. The uncompressed limits are 16 KiB for `manifest.json`, 128 bytes for `manifest.sig`, and 64 KiB for `payload.json`. The panel reads entries in memory. It never extracts package contents onto the server filesystem.

### Dashboard link extension

```json
{"links":[{"label":"Account activity","target":"activity"}]}
```

Save this as `payload.json`. Compute SHA-256 over the exact file bytes, including its final newline. A manifest looks like this (replace the checksum with the computed lowercase hex string before signing):

```json
{"id":"example.activity","version":"1.0.0","api":1,"kind":"extension","name":"Account activity","description":"Adds the account activity link to the dashboard.","permissions":["dashboard.links"],"requires":{},"sha256":"REPLACE_WITH_PAYLOAD_DIGEST"}
```

Use a three-component release version. IDs have the form `publisher.package`. The configured key for that publisher must sign the exact bytes of `manifest.json`. Store the base64 detached signature in `manifest.sig`. Signing and packaging on the publisher's machine can use OpenSSL with an Ed25519 private key:

```sh
openssl pkeyutl -sign -rawin -inkey publisher-ed25519.pem -in manifest.json | openssl base64 -A > manifest.sig
zip -j package.zip manifest.json manifest.sig payload.json
```

The supported link targets are `dashboard`, `account`, `activity` and `ssh-keys`. The hook accepts one to six text links and maps each target to a built-in OMCP route. Existing access controls still apply. The panel renders labels as text. It accepts no JavaScript, PHP, shell commands, markup or third-party URLs.

### Themes

Set `kind` to `theme`, request `appearance.theme`, and use a theme editor JSON export as the payload. Referenced media must already exist in the panel's local branding directory. Enable the release, then select **Apply theme to panel** to copy its validated settings into the global theme editor. The appearance history supports undoing that change independently of the package.

### Dependencies and lifecycle

`requires` maps package IDs to exact versions. Import dependencies and enable them first. An administrator reviews the permission when activating each release. Dependency cycles, missing active versions and replacing a version needed by another active package are rejected. Importing the same signed version is idempotent. Published versions are immutable. Administrators can roll back to a previously active imported version, disable a package, and remove a disabled package and its imported versions. The database records each change and its actor. At most 128 packages and 24 versions per package can be installed.

Removing a publisher's key from configuration and reloading the configuration cache suppresses its dashboard hooks and dependent hooks on subsequent requests. Theme settings already applied are an independent saved revision. For key rotation, issue a new package version signed with the replacement key. The registry supports administrator-provided packages. A public distribution service, Blueprint execution and arbitrary application hooks are outside this API.
