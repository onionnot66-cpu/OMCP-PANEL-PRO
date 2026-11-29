package main

import (
 "bytes"
 "context"
 "encoding/json"
 "errors"
 "fmt"
 "io"
 "os"
 "os/exec"
 "path/filepath"
 "strings"
 "sync"
 "time"
)

type fleetTunnelProfile struct {
 Instance string `json:"instance_id"`
 Tunnel tunnelConfig `json:"tunnel"`
}
func(f *fleet) loadTunnelProfiles(path string)error{
 if e:=outsideGameDir(f.root,path);e!=nil{return errors.New("tunnel profiles must be outside fleet storage")}
 b,e:=readPrivateFile(path,65536);if e!=nil{return e}
 d:=json.NewDecoder(bytes.NewReader(b));d.DisallowUnknownFields()
 var profiles []fleetTunnelProfile
 if e=d.Decode(&profiles);e!=nil{return e}
 var extra any
 if e=d.Decode(&extra);e!=io.EOF{return errors.New("unexpected trailing tunnel profile data")}
 if len(profiles)<1||len(profiles)>32{return errors.New("invalid number of tunnel profiles")}
 selected:=map[string]tunnelConfig{}
 endpoints:=map[string]bool{}
 for _,p:=range profiles{
  t:=p.Tunnel
  if !instanceIDPattern.MatchString(p.Instance)||f.servers[p.Instance]==nil||f.ports[p.Instance]!=t.LocalPort{return errors.New("tunnel must match locally reserved instance port")}
  if _,ok:=selected[p.Instance];ok{return errors.New("duplicate instance tunnel")}
  if e=t.validate();e!=nil{return e}
  for _,key:=range []string{t.IdentityFile,t.KnownHostsFile}{
   resolved,e:=filepath.EvalSymlinks(key);if e!=nil{return e}
   if resolved!=key||outsideGameDir(f.root,resolved)!=nil{return errors.New("tunnel credentials must be outside fleet and not symlinked")}
  }
  endpoint:=fmt.Sprintf("%s:%d:%d",strings.ToLower(t.Gateway),t.GatewayPort,t.RemotePort)
  if endpoints[endpoint]{return errors.New("duplicate remote gateway port")}
  endpoints[endpoint]=true
  if retired,e:=f.retired(p.Instance);e!=nil||retired{return errors.New("cannot configure tunnel for retired instance")}
  selected[p.Instance]=t
 }
 ssh,e:=exec.LookPath("ssh");if e!=nil{return errors.New("OpenSSH client required")}
 f.tunnelProfiles=selected
 f.tunnelSSH=ssh
 return nil
}

// Profiles are immutable while the connector runs. Each supervisor has one
// worker and one tunnel monitor. Process state is accessed under the same lock.
func(f *fleet) runTunnels(ctx context.Context){
 var wg sync.WaitGroup
 for id,profile:=range f.tunnelProfiles{
  s,_:=f.lookup(id)
  wg.Add(1)
  go func(s *supervisor,t tunnelConfig){
   defer wg.Done()
   f.monitorTunnel(ctx,s,t,func(ctx context.Context)error{
    if e:=t.validate();e!=nil{return e}
    cmd:=exec.CommandContext(ctx,f.tunnelSSH,t.args()...)
    cmd.Env=[]string{"PATH=/usr/local/bin:/usr/bin:/bin","LANG=C.UTF-8"}
    cmd.Stdout=os.Stdout;cmd.Stderr=os.Stderr
    return cmd.Run()
   },time.Second)
  }(s,profile)
 }
 for id,profile:=range f.providerProfiles{
  s,_:=f.lookup(id)
  wg.Add(1)
  go func(s *supervisor,p providerProfile){
   defer wg.Done()
   f.monitorTunnel(ctx,s,tunnelConfig{},p.run,time.Second)
  }(s,profile)
 }
 wg.Wait()
}
func(f *fleet) monitorTunnel(ctx context.Context,s *supervisor,t tunnelConfig,runner tunnelRunner,interval time.Duration){
 ticker:=time.NewTicker(interval);defer ticker.Stop()
 var cancel context.CancelFunc
 var done <-chan struct{}
 stop:=func(){if cancel!=nil{cancel();<-done;cancel=nil;done=nil}}
 defer stop()
 for{
  select{case <-ctx.Done():return;case <-ticker.C:}
  // Never delay a game action waiting for the monitor. A blocked action is
  // treated as unknown state; keep existing forwarding until it returns.
  if !s.mu.TryLock(){continue}
  running:=s.running()
  s.mu.Unlock()
  if !running{stop();continue}
  if cancel==nil{
   cancel,done=startMonitoredTunnel(ctx,runner)
  }
 }
}

func startMonitoredTunnel(ctx context.Context,runner tunnelRunner)(context.CancelFunc,<-chan struct{}){
 runCtx,cancel:=context.WithCancel(ctx)
 done:=make(chan struct{})
 go func(){defer close(done);defer cancel();_ = superviseTunnel(runCtx,runner,tunnelWait)}()
 return cancel,done
}
