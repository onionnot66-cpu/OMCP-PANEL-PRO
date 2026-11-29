# Binary admin file transfers

The offline Advanced server files manager supports upload of a new binary
file and download of a previously inspected regular file (up to 32 MiB).
Select an isolated Docker/Podman instance, stop it, enable
--allow-fleet-advanced-files and select a relative path. Upload never
overwrites; download requires its inspection digest. The existing
leased connector transfer channel carries bytes over HTTPS and validates
size and SHA-256. Files use the private, capacity-limited panel spool,
expire after one hour and are scoped to the node/instance/job. The
administrator download is an attachment with a generic .bin filename;
rename it locally as needed. No owner access, arbitrary host paths,
symlinks, live writes or unbounded storage are enabled.
