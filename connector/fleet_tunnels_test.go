package main

import (
 "context"
 "encoding/json"
 "os"
 "os/exec"
 "path/filepath"
 "testing"
 "time"
)
func TestFleetTunnelProfiles(t *testing.T){
 if _,e:=exec.LookPath("ssh");e!=nil{t.Skip("OpenSSH client missing")}
 root:=t.TempDir();private:=t.TempDir()
 id:="aaaaaaaa-aaaa-4aaa-aaaa-aaaaaaaaaaaa"
 key,hosts:=filepath.Join(private,"key"),filepath.Join(private,"hosts")
 for _,p:=range []string{key,hosts}{if e:=os.WriteFile(p,[]byte("fixture"),0600);e!=nil{t.Fatal(e)}}
 cfg:=tunnelConfig{Gateway:"gateway.example.com",GatewayPort:22,User:"omcp",IdentityFile:key,KnownHostsFile:hosts,LocalPort:25565,RemotePort:25570}
 f:=&fleet{root:root,servers:map[string]*supervisor{id:{}},ports:map[string]int{id:25565}}
 path:=filepath.Join(private,"tunnels.json")
 write:=func(profiles []fleetTunnelProfile){b,e:=json.Marshal(profiles);if e!=nil{t.Fatal(e)};if e=os.WriteFile(path,b,0600);e!=nil{t.Fatal(e)}}
 write([]fleetTunnelProfile{{id,cfg}})
 if e:=f.loadTunnelProfiles(path);e!=nil{t.Fatal(e)}
 cfg.LocalPort=25566;write([]fleetTunnelProfile{{id,cfg}})
 if e:=f.loadTunnelProfiles(path);e==nil{t.Fatal("mismatched local port accepted")}
 cfg.LocalPort=25565;write([]fleetTunnelProfile{{id,cfg},{id,cfg}})
 if e:=f.loadTunnelProfiles(path);e==nil{t.Fatal("duplicate profile accepted")}
}
func TestFleetTunnelLifecycle(t *testing.T){
 ctx,cancel:=context.WithCancel(context.Background());defer cancel()
 s:=&supervisor{}
 f:=&fleet{}
 started,stopped:=make(chan struct{},2),make(chan struct{},2)
 done:=make(chan struct{})
 go func(){defer close(done);f.monitorTunnel(ctx,s,tunnelConfig{},func(ctx context.Context)error{started<-struct{}{};<-ctx.Done();stopped<-struct{}{};return ctx.Err()},5*time.Millisecond)}()
 select{case <-started:t.Fatal("tunnel started without game");case <-time.After(25*time.Millisecond):}
 s.mu.Lock();s.cmd=&exec.Cmd{};s.done=make(chan error,1);s.mu.Unlock()
 select{case <-started:case <-time.After(time.Second):t.Fatal("tunnel did not start")}
 s.mu.Lock();s.done<-nil;s.mu.Unlock()
 select{case <-stopped:case <-time.After(time.Second):t.Fatal("tunnel did not stop")}
 cancel()
 select{case <-done:case <-time.After(time.Second):t.Fatal("monitor did not exit")}
}
