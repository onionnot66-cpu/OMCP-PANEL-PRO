package main

import (
 "encoding/base64"
 "strings"
 "testing"
)
func TestDirectSFTPKeyAndArgs(t *testing.T){
 blob:=append([]byte("\x00\x00\x00\x0bssh-ed25519\x00\x00\x00\x20"),make([]byte,32)...)
 key:="ssh-ed25519 "+base64.StdEncoding.EncodeToString(blob)
 if _,err:=directSFTPKey([]byte(key+" comment\n"));err!=nil{t.Fatal(err)}
 if _,err:=directSFTPKey([]byte("command=\"bad\" "+key));err==nil{t.Fatal("accepted injected key options")}
 if _,err:=directSFTPKey([]byte(key+"\n"+key));err==nil{t.Fatal("accepted multiple keys")}
 args:=strings.Join(directSFTPArgs("podman","sha256:approved","test","nonce","/game","/keys",2223)," ")
 for _,want:=range []string{"--userns=host","--pull=never","--read-only","127.0.0.1:2223:2222/tcp","/game:/jail/server:rw,Z","/keys:/omcp-keys:ro,Z"}{if !strings.Contains(args,want){t.Errorf("missing %s",want)}}
}
