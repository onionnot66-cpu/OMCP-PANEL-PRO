# Modrinth server packs

An administrator can search compatible releases, stage a specific SHA-512, review the loader and install into a fresh reservation. Select a rootless Docker or Podman node. The connector verifies each required index file against its declared size and SHA-512, skips optional and client-only downloads, then applies common and server-specific overrides. Supported content paths are mods/*.jar, config/ and defaultconfigs/. Required files must have an HTTPS download on cdn.modrinth.com. Unsupported server paths or origins stop the installation. World directories, startup scripts and server.properties cannot be supplied by the pack.

## Operator configuration

Enable `--allow-fleet-modpacks --fleet-modpack-bases /srv/omcp-loader-bases`. The bases directory must belong to the connector account, have mode 0700, and be separate from the fleet. Each supported combination has two operator-provided files:

```text
<base>/<fabric|forge|neoforge|quilt>/<minecraft-version>/<exact-loader-version>.zip
<base>/<fabric|forge|neoforge|quilt>/<minecraft-version>/<exact-loader-version>.json
```

Prepare the ZIP with the official server loader in a separate build environment. Include its required runtime libraries. Use a private, mode-0600 JSON profile containing `sha256` (the complete base archive), `java_image` (the exact locally approved sha256 image ID) and `launch`. Fabric and Quilt bases can use `jar` with the launcher at server.jar. For modern Forge or NeoForge choose `forge_args` or `neoforge_args` with the generated unix_args.txt in the standard libraries tree. Ensure the approved image contains the Java version required by the base. The connector never runs a loader installer on the host or selects an image supplied by a modpack.

The pack index selects the exact loader version. A missing base, image mismatch, unsupported dependency declaration or checksum failure aborts the operation. Archive paths and expanded sizes are bounded. The local build uses at most 2 GiB of expanded data or the smaller reservation disk budget, plus the staged input archive. Provision disk capacity separately for operating-system and filesystem overhead.

Installation requires explicit EULA acceptance. Files are assembled outside the runtime mount. Publication requires exclusive creation of the new instance directory. A partial publication retains .omcp-pack-incomplete and blocks startup. Inspect and archive that directory locally before retrying. Re-staging replaces the review artifact only. Existing-world migration, in-place pack updates and automatic distribution of loader bases remain open.

## Fabric launcher base helper

The optional `omcp-connect loader-base --root /private/bases --minecraft VERSION --loader LOADER_VERSION --installer INSTALLER_VERSION --sha256 APPROVED_LAUNCHER_SHA256 --image sha256:APPROVED_IMAGE_ID` downloads the exact official Fabric Meta generated server launcher and creates the matching ZIP/profile without executing Java. The operator must independently approve the actual launcher digest; the generated launcher endpoint does not supply a trusted pinned SHA-256 in this workflow. No automatic trust-on-first-download. This helper does not prefetch runtime libraries; the launcher may download them at first boot inside the approved container. It refuses overwrite and a bad digest. An incomplete ZIP/profile pair requires local reconciliation. Forge/NeoForge/Quilt can use the isolated builder below. See https://fabricmc.net/use/server/.

## Forge, NeoForge and Quilt base builder

Run the same loader-base command with --family forge, neoforge or quilt, --engine podman or docker, the exact Minecraft/loader release, --sha256 of the independently approved official installer artifact, and an approved local Java image. Quilt additionally needs --installer. The helper fetches only fixed official Maven URLs and runs the pinned installer in a dedicated rootless container with one writable staging mount, read-only installer, resource limits, and no game or credential mounts. It packages only recognized launch artifacts and libraries, never the generated shell scripts. It does not boot the Minecraft server or accept the EULA for you. Modern Forge/NeoForge args layouts and Quilt launcher are supported; unsupported older layouts fail closed. Dependency downloads are made by the reviewed upstream installer and are not independently pinned by OMCP. Build disk consumption during the installer is not a hard quota: use a dedicated quota-limited build filesystem. The final base has bounded size and a local SHA-256 profile. Fixture tests verify plan construction and packaging, not real upstream install/boot. See https://docs.neoforged.net/user/docs/server/ and https://quiltmc.org/en/install/server/.
