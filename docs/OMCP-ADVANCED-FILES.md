# Advanced admin file manager

Enable --allow-fleet-advanced-files on an isolated rootless Docker/Podman
fleet. Stop the game and ensure no local operator modifies files while a job
runs. The legacy text/properties editor remains separate.

The advanced manager traverses server-relative paths through Linux directory
descriptors and refuses symlinks, hardlinked files, foreign ownership,
special files and protected runtime paths. Browse paginated folders, inspect
files, create folders, edit UTF-8 text, rename/move paths without overwrite
and delete regular files or empty directories. A prior content digest is
required for file replacement, rename and deletion. Folder mutations use
an explicit confirmation and directory type check.

Limits: 8192 entries per directory, 20 entries per response, 2 KiB text editor,
256 MiB content hashing, 512-byte paths. Binary uploads/downloads and recursive
deletion are not implemented by this job-based editor. Never expose it to
untrusted owners or give it host filesystem access.
