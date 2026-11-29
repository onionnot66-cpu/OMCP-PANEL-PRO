package main

import "testing"

func TestPackContentScope(t *testing.T) {
	for path,want:=range map[string]bool{"mods/a.jar":true,"config/tool/config.toml":true,"defaultconfigs/a.json":true,"server.jar":false,"config/../server.jar":false,"mods/sub/a.jar":false,"config/.private":false,"world/level.dat":false} {
		if packContentPath(path)!=want {t.Errorf("unexpected content scope for %q",path)}
	}
}
