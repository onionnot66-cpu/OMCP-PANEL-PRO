# Locally managed game tunnels

OMCP Connect supports lifecycle supervision for preconfigured Playit (playitd),
ngrok, FRP and Rathole clients in addition to the existing SSH tunnel profiles.

Install the provider binary separately from a trusted release. Use a dedicated
private config per instance and configure it to forward only that server's
reserved localhost TCP port. For Playit provision the agent secret and mapping
with the provider first; use a separate private IPC socket per agent. For ngrok
configure a named TCP endpoint in the config. For FRP and Rathole provision the
matching remote relay and restrict its bind ports and authentication.

Example private JSON profile list (mode 0600, outside fleet storage):

```json
[
  {
    "instance_id": "12345678-1234-1234-1234-123456789abc",
    "provider": "ngrok",
    "local_port": 25565,
    "config": "/home/omcp/.omcp-connect/ngrok.yml",
    "name": "minecraft"
  }
]
```

Pass `--fleet-provider-tunnels /absolute/private/profiles.json` alongside the
existing fleet flags. The connector starts the selected foreground client when
the server runs and stops it when the server stops, with backoff on failure.
Only one SSH or external provider profile per instance is accepted. Provider
configs are trusted operator inputs: OMCP validates profile identity, declared
local port and file privacy, not the contents of each vendor format. Do not
accept tenant-provided configs. No provider tokens are submitted to the panel.
Register the provider-assigned public endpoint in the existing network manager.
Automatic provider account creation, remote allocation and endpoint discovery
are not implemented by this lifecycle adapter. Public connectivity must be
verified independently. Native fleets are trusted single-operator only.
