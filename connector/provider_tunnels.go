package main

import (
 "bytes"
 "context"
 "encoding/json"
 "errors"
 "io"
 "os"
 "os/exec"
 "path/filepath"
 "regexp"
)

type providerProfile struct {
 Instance string `json:"instance_id"`
 Provider string `json:"provider"`
 LocalPort int `json:"local_port"`
 Config string `json:"config"`
 Name string `json:"name,omitempty"`
 Socket string `json:"socket,omitempty"`
 binary string
}
var providerName=regexp.MustCompile("^[A-Za-z0-9][A-Za-z0-9_-]{0,63}$")

// Provider files are trusted local operator configuration, never panel input.
// The operator must configure exactly the reserved TCP endpoint; these formats
// may contain other forwarding or proxy features and are not sandboxed parsers.
func(p providerProfile) commandArgs()(string,[]string,error){
 switch p.Provider{
 case "ngrok":
  if !providerName.MatchString(p.Name)||p.Socket!=""{return "",nil,errors.New("ngrok requires one named endpoint")}
  return "ngrok",[]string{"start",p.Name,"--config",p.Config},nil
 case "frp":
  if p.Name!=""||p.Socket!=""{return "",nil,errors.New("FRP uses a dedicated client config")}
  return "frpc",[]string{"-c",p.Config},nil
 case "rathole":
  if p.Name!=""||p.Socket!=""{return "",nil,errors.New("Rathole uses a dedicated client config")}
  return "rathole",[]string{"--client",p.Config},nil
 case "playit":
  if p.Name!=""||!sshFilePath.MatchString(p.Socket)||filepath.Clean(p.Socket)!=p.Socket{return "",nil,errors.New("Playit requires a dedicated absolute IPC socket")}
  return "playitd",[]string{"--secret-path",p.Config,"--socket-path",p.Socket},nil
 default:return "",nil,errors.New("unsupported provider")
 }
}
func privateProviderFile(root,path string)error{
 if !sshFilePath.MatchString(path)||filepath.Clean(path)!=path{return errors.New("provider configuration must be canonical absolute path")}
 resolved,e:=filepath.EvalSymlinks(path)
 if e!=nil||resolved!=path||outsideGameDir(root,path)!=nil{return errors.New("provider configuration must be outside fleet and not symlinked")}
 b,e:=readPrivateFile(path,65536)
 if e!=nil||len(b)==0{return errors.New("provider configuration must be nonempty private file")}
 return nil
}
func(f *fleet) loadProviderProfiles(path string)error{
 if e:=privateProviderFile(f.root,path);e!=nil{return e}
 b,e:=readPrivateFile(path,65536);if e!=nil{return e}
 d:=json.NewDecoder(bytes.NewReader(b));d.DisallowUnknownFields()
 var profiles []providerProfile
 if e=d.Decode(&profiles);e!=nil{return e}
 var extra any
 if e=d.Decode(&extra);e!=io.EOF{return errors.New("unexpected provider profile data")}
 if len(profiles)<1||len(profiles)>32{return errors.New("invalid number of provider profiles")}
 selected:=map[string]providerProfile{}
 used:=map[string]bool{}
 for _,p:=range profiles{
  if !instanceIDPattern.MatchString(p.Instance)||f.servers[p.Instance]==nil||p.LocalPort!=f.ports[p.Instance]{return errors.New("provider profile must match reserved instance port")}
  if _,ok:=selected[p.Instance];ok{return errors.New("duplicate provider instance")}
  if _,ok:=f.tunnelProfiles[p.Instance];ok{return errors.New("instance already has SSH tunnel")}
  if used[p.Config]{return errors.New("provider configs must be dedicated to one instance")}
  if e=privateProviderFile(f.root,p.Config);e!=nil{return e}
  name,_,e:=p.commandArgs();if e!=nil{return e}
  if p.Socket!=""{
   if used[p.Socket]||p.Socket==p.Config{return errors.New("invalid or duplicate provider IPC socket")}
   parent:=filepath.Dir(p.Socket)
   resolved,e:=filepath.EvalSymlinks(parent)
   st,se:=os.Stat(parent)
   if e!=nil||se!=nil||resolved!=parent||outsideGameDir(f.root,parent)!=nil||!st.IsDir()||st.Mode().Perm()&0077!=0{return errors.New("provider socket requires a real private parent")}
   if _,e=os.Lstat(p.Socket);!os.IsNotExist(e){return errors.New("provider socket already exists; stop old agent and reconcile locally")}
   used[p.Socket]=true
  }
  if retired,e:=f.retired(p.Instance);e!=nil||retired{return errors.New("cannot configure retired instance")}
  binary,e:=exec.LookPath(name);if e!=nil{return e}
  p.binary,e=filepath.Abs(binary);if e!=nil{return e}
  selected[p.Instance]=p
  used[p.Config]=true
 }
 f.providerProfiles=selected
 return nil
}
func(p providerProfile) run(ctx context.Context)error{
 _,args,e:=p.commandArgs();if e!=nil{return e}
 cmd:=exec.CommandContext(ctx,p.binary,args...)
 // Do not inherit panel secrets or print provider credentials/logs.
 cmd.Env=[]string{"PATH=/usr/local/bin:/usr/bin:/bin","HOME="+os.Getenv("HOME"),"LANG=C.UTF-8"}
 cmd.Stdout=io.Discard;cmd.Stderr=io.Discard
 return cmd.Run()
}
