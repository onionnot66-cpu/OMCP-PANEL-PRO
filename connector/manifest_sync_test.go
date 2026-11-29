package main

import (
 "context"
 "net"
 "testing"
)

func TestLiveManifestAdmission(t *testing.T){
 l,e:=net.Listen("tcp",":0");if e!=nil{t.Fatal(e)}
 port:=l.Addr().(*net.TCPAddr).Port;l.Close()
 id:="aaaaaaaa-aaaa-4aaa-aaaa-aaaaaaaaaaaa"
 f:=&fleet{root:t.TempDir(),backend:"native",provision:true,servers:map[string]*supervisor{},ports:map[string]int{}}
 p:=jobPayload{InstanceID:id,Port:port,Memory:512,Runtime:"native"}
 policy:=&manifestPolicy{budget:1024,first:1024,last:65535}
 entries:=[]fleetEntry{{ID:id,Port:port,Memory:512}}
 bad:=p;bad.Memory=256
 if e=f.admitManifest(context.Background(),entries,bad,policy);e==nil{t.Fatal("accepted mismatched reservation")}
 if e=f.admitManifest(context.Background(),entries,p,policy);e!=nil{t.Fatal(e)}
 s,got:=f.lookup(id);if s==nil||got!=port||s.memory!=512{t.Fatal("missing supervisor")}
 other:="bbbbbbbb-bbbb-4bbb-bbbb-bbbbbbbbbbbb"
 p.InstanceID=other;entries[0].ID=other
 if e=f.admitManifest(context.Background(),entries,p,policy);e==nil{t.Fatal("reused locally retained port")}
}
func TestLiveManifestOccupiedPort(t *testing.T){
 l,e:=net.Listen("tcp",":0");if e!=nil{t.Fatal(e)};defer l.Close()
 port:=l.Addr().(*net.TCPAddr).Port
 id:="aaaaaaaa-aaaa-4aaa-aaaa-aaaaaaaaaaaa"
 f:=&fleet{root:t.TempDir(),backend:"native",provision:true,servers:map[string]*supervisor{},ports:map[string]int{}}
 p:=jobPayload{InstanceID:id,Port:port,Memory:512}
 if e=f.admitManifest(context.Background(),[]fleetEntry{{ID:id,Port:port,Memory:512}},p,&manifestPolicy{budget:1024,first:1024,last:65535});e==nil{t.Fatal("accepted occupied port")}
}
