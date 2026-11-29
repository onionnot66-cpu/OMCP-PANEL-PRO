package main

import "testing"

func TestTrustedNativeToolsDoNotEnableOwnerActions(t *testing.T){
 f:=&fleet{backend:"native",allowOwnerControls:true}
 if f.offlineToolsAllowed(){t.Fatal("native tools implicitly enabled")}
 f.allowTrustedNativeTools=true
 if !f.offlineToolsAllowed(){t.Fatal("trusted native tools unavailable")}
 if f.ownerActionAllowed("instance.start"){t.Fatal("native owner control enabled")}
 f.backend="none"
 if f.offlineToolsAllowed(){t.Fatal("tools enabled without runtime")}
}
