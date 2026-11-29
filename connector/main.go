package main

import (
 "context"
 "bufio"
 "bytes"
 "encoding/json"
 "errors"
 "flag"
 "fmt"
 "io"
 "net/http"
 "net/url"
 "os"
 "os/exec"
 "os/signal"
 "path/filepath"
 "runtime"
 "strings"
 "syscall"
 "time"
)

type config struct {
 Panel string `json:"panel"`
 Node int `json:"node_id"`
 Credential string `json:"credential"`
}

var client = &http.Client{
 Timeout: 15 * time.Second,
 CheckRedirect: func(*http.Request, []*http.Request) error { return http.ErrUseLastResponse },
}

func call(c config, endpoint, token string, payload any, result any) error {
 return callContext(context.Background(),c,endpoint,token,payload,result)
}

type panelHTTPError struct { endpoint string; status int }
func (e panelHTTPError) Error() string {return fmt.Sprintf("%s: HTTP %d", e.endpoint, e.status)}

func callContext(ctx context.Context,c config, endpoint, token string, payload any, result any) error {
 body, err := json.Marshal(payload)
 if err != nil { return err }
 req, err := http.NewRequestWithContext(ctx,http.MethodPost, c.Panel+"/api/omcp/v1/"+endpoint, bytes.NewReader(body))
 if err != nil { return err }
 req.Header.Set("Authorization", "Bearer "+token)
 req.Header.Set("Content-Type", "application/json")
 req.Header.Set("Accept", "application/json")
 resp, err := client.Do(req)
 if err != nil { return err }
 defer resp.Body.Close()
 if resp.StatusCode != 200 { return panelHTTPError{endpoint,resp.StatusCode} }
 return json.NewDecoder(io.LimitReader(resp.Body, 65536)).Decode(result)
}

func validate(c config) error {
 u, err := url.Parse(c.Panel)
 if err != nil || u.Scheme != "https" || u.Hostname() == "" || u.User != nil || u.RawQuery != "" || u.Fragment != "" || (u.Path != "" && u.Path != "/") || c.Node < 1 {
  return errors.New("HTTPS panel origin and positive node ID required")
 }
 return nil
}

func available(name string) bool { _, err := exec.LookPath(name); return err == nil }

func capabilities() map[string]any {
 return map[string]any{"os":runtime.GOOS,"arch":runtime.GOARCH,"cpus":runtime.NumCPU(),"root":os.Geteuid()==0,"docker_cli":available("docker"),"systemd_cli":available("systemctl"),"java_cli":available("java")}
}

func save(path string, c config) error {
 if err := os.MkdirAll(filepath.Dir(path),0700); err != nil { return err }
 b, err := json.Marshal(c)
 if err != nil { return err }
 f, err := os.OpenFile(path,os.O_WRONLY|os.O_CREATE|os.O_EXCL,0600)
 if err != nil { return err }
 if _, err = f.Write(b); err != nil { f.Close(); os.Remove(path); return err }
 if err = f.Close(); err != nil { os.Remove(path) }
 return err
}

func run() error {
 home, err := os.UserHomeDir()
 if err != nil { return err }
 path := flag.String("config",filepath.Join(home,".omcp-connect","config.json"),"private credential file")
 panel := flag.String("panel","","HTTPS panel origin")
 node := flag.Int("node",0,"node ID")
 enroll := flag.Bool("enroll",false,"enroll a new connector; read token from stdin")
 trustedDir := flag.String("trusted-native-dir", "", "opt-in local trusted Minecraft directory; never use for untrusted tenants")
 trustedMemory := flag.Int("trusted-native-memory", 1024, "Java heap MiB, not a hard limit")
 provision := flag.Bool("allow-native-provision", false, "allow admin to create only the configured new trusted directory")
 allowConsole := flag.Bool("allow-native-console",false,"enable restricted Minecraft console commands from admin")
 fleetRoot:=flag.String("trusted-fleet-root","","private directory for locally authorized instances")
 fleetManifest:=flag.String("trusted-fleet-manifest","","private JSON allowlist of instance IDs, ports and heap budgets")
 syncManifest:=flag.Bool("sync-fleet-manifest",false,"authorize panel reservations at startup and on new jobs within local bounds")
 syncPortStart:=flag.Int("fleet-port-start",25565,"first allowed TCP port for synced reservations")
 syncPortEnd:=flag.Int("fleet-port-end",25664,"last allowed TCP port for synced reservations")
 fleetBudget:=flag.Int("trusted-fleet-memory",0,"total permitted Java heap MiB")
 selectedRuntime:=flag.String("runtime","","none, native, podman, or docker (rootless engines only)")
 imageID:=flag.String("fleet-image","","approved local image ID for the selected container runtime")
 fleetImage:=flag.String("fleet-podman-image","","optional approved local rootless Podman image ID (sha256:...)")
 fleetCPUs:=flag.Int("fleet-podman-cpus",2,"container CPU limit per instance")
 trustedNativeTools:=flag.Bool("allow-trusted-native-tools",false,"enable offline admin backups and advanced files for trusted native workloads; not tenant isolation")
 allowAdvancedFiles:=flag.Bool("allow-fleet-advanced-files",false,"enable isolated offline admin nested file operations")
 allowFiles:=flag.Bool("allow-fleet-files",false,"enable bounded offline admin text file operations")
 allowOwnerControls:=flag.Bool("allow-trusted-owner-controls",false,"allow restricted power and console for explicitly trusted owners of container fleets")
 allowPlugins:=flag.Bool("allow-fleet-plugins",false,"enable offline trusted admin Modrinth plugin management on container fleets")
 allowWorlds:=flag.Bool("allow-fleet-worlds",false,"enable offline trusted admin world backups and restore on container fleets")
 allowVersions:=flag.Bool("allow-fleet-versions",false,"enable offline trusted admin same-software version upgrades")
 packBases:=flag.String("fleet-modpack-bases","","private approved loader bases directory for fresh modpack installations")
 allowModpacks:=flag.Bool("allow-fleet-modpacks",false,"enable admin verified modpack archive staging (not installation)")
 allowLiveConsole:=flag.Bool("allow-fleet-live-console",false,"send bounded trusted fleet console snapshots for explicitly granted owners")
 providerTunnels:=flag.String("fleet-provider-tunnels","","private local Playit, ngrok, FRP or Rathole profiles")
 fleetTunnels:=flag.String("fleet-tunnels","","private local SSH gateway profile list for automatic game lifecycle forwarding")
 allowSftpBridge:=flag.Bool("allow-fleet-sftp-bridge",false,"enable admin offline world ZIP exchange with dedicated root-managed SFTP staging accounts")
 flag.Parse()
 backend,err:=selectRuntime(*selectedRuntime,*trustedDir!="",*fleetRoot!="",*fleetImage,*imageID);if err!=nil{return err}
 if (*fleetTunnels!="" || *providerTunnels!="") && *fleetRoot==""{return errors.New("fleet tunnels require trusted fleet configuration")}
 if *allowSftpBridge && (backend!="docker"&&backend!="podman"){return errors.New("SFTP staging bridge requires container fleet")}
 if *allowSftpBridge && !*allowWorlds{return errors.New("SFTP bridge requires offline world management")}
 if *allowLiveConsole && !*allowOwnerControls{return errors.New("live console requires trusted owner controls")}
 if *packBases!="" && !*allowModpacks{return errors.New("loader bases require --allow-fleet-modpacks")}
 if *allowModpacks && (backend!="docker" && backend!="podman"){return errors.New("modpack staging requires a container fleet")}
 if *allowVersions && (backend!="docker" && backend!="podman"){return errors.New("version management requires a container fleet")}
 if *trustedNativeTools && (backend!="native"||*fleetRoot==""){return errors.New("trusted native tools require native fleet mode")}
 if *allowWorlds && (*fleetRoot==""||backend!="docker"&&backend!="podman"&&!*trustedNativeTools){return errors.New("world management requires isolated fleet or explicit trusted native tools")}
 if *allowPlugins && (backend!="docker" && backend!="podman"){return errors.New("plugin management requires a container fleet")}
 if *allowOwnerControls && (backend!="docker" && backend!="podman"){return errors.New("trusted owner controls require a container fleet")}
 if *allowAdvancedFiles && (*fleetRoot==""||backend!="docker"&&backend!="podman"&&!*trustedNativeTools){return errors.New("advanced files require isolated fleet or explicit trusted native tools")}
 if *allowFiles && *fleetRoot==""{return errors.New("file manager requires trusted fleet mode")}
 if *fleetImage!="" && *fleetRoot==""{return errors.New("Podman requires trusted fleet mode")}
 if *syncManifest && (*fleetRoot==""||*fleetManifest!=""||*syncPortStart<1024||*syncPortEnd>65535||*syncPortEnd<*syncPortStart){return errors.New("sync requires a fleet root, valid local port range and no static manifest")}
 if (!*syncManifest && (*fleetRoot=="")!=(*fleetManifest=="")) || (*fleetRoot!="" && *trustedDir!=""){return errors.New("choose single native mode or a complete fleet configuration")}
 if *allowConsole && *trustedDir=="" && *fleetRoot==""{return errors.New("console requires --trusted-native-dir")}
 if *provision && *trustedDir=="" && *fleetRoot=="" {return errors.New("provision requires --trusted-native-dir")}
 var c config
 if *enroll {
  c = config{Panel:strings.TrimRight(*panel,"/"),Node:*node}
  if err := validate(c); err != nil { return err }
  if _, err := os.Lstat(*path); !os.IsNotExist(err) { return errors.New("config already exists or cannot be inspected") }
  fmt.Fprintln(os.Stderr,"Enter one-time token via private stdin (terminal input may echo):")
  scanner := bufio.NewScanner(os.Stdin)
  if !scanner.Scan() { return errors.New("missing enrollment token") }
  token := strings.TrimSpace(scanner.Text())
  if len(token)!=64 { return errors.New("invalid enrollment token length") }
  var out struct { Credential string `json:"credential"` }
  if err := call(c,"enroll",token,map[string]any{"node_id":c.Node},&out); err != nil { return err }
  if len(out.Credential)!=64 { return errors.New("invalid credential response") }
  c.Credential=out.Credential
  if err := save(*path,c); err != nil { return fmt.Errorf("enrollment consumed; rotate token before retry: %w",err) }
  fmt.Println("Enrollment saved. Start OMCP Connect with the chosen runtime flags.")
  if *trustedDir=="" && *fleetRoot==""{return nil}
 } else {
  b, err := readPrivateFile(*path,65536)
  if err != nil { return err }
  if err := json.Unmarshal(b,&c); err != nil { return err }
 }
 if err := validate(c); err != nil { return err }
 if len(c.Credential)!=64 { return errors.New("invalid stored credential") }
 var native *supervisor
 if *trustedDir!="" {
  native,err=openSupervisor(*trustedDir,*trustedMemory,*provision)
  if err!=nil{return err}
  native.allowConsole=*allowConsole
  defer native.close()
  if err=outsideGameDir(native.dir,*path);err!=nil{return err}
 }
 var multi *fleet
 if *fleetRoot!=""{
  if *syncManifest{
   root,e:=filepath.EvalSymlinks(*fleetRoot);if e!=nil{return e};root,e=filepath.Abs(root);if e!=nil{return e}
   if e=outsideGameDir(root,*path);e!=nil{return errors.New("synced fleet requires credential outside fleet root")}
   entries,e:=fetchFleetManifest(c,backend,*syncPortStart,*syncPortEnd);if e!=nil{return e}
   multi,err=openFleetEntries(root,entries,*fleetBudget,*provision,*allowConsole,true)
  }else{multi,err=openFleet(*fleetRoot,*fleetManifest,*fleetBudget,*provision,*allowConsole)}
  if err!=nil{return err}
  defer multi.close()
  multi.allowFiles=*allowFiles
  multi.allowTrustedNativeTools=*trustedNativeTools
  multi.allowAdvancedFiles=*allowAdvancedFiles
  multi.allowOwnerControls=*allowOwnerControls
  multi.allowPlugins=*allowPlugins
  multi.allowWorlds=*allowWorlds
  multi.allowSftpBridge=*allowSftpBridge
  multi.allowVersions=*allowVersions
  multi.allowModpacks=*allowModpacks
  if *packBases!=""{
   base,err:=filepath.EvalSymlinks(*packBases);if err!=nil{return err}
   base,err=filepath.Abs(base);if err!=nil{return err}
   info,err:=os.Stat(base);if err!=nil || !info.IsDir() || info.Mode().Perm()&0077!=0 || info.Sys().(*syscall.Stat_t).Uid!=uint32(os.Geteuid()){return errors.New("loader bases require a private operator directory")}
   if err=outsideGameDir(multi.root,base);err!=nil{return errors.New("loader bases must be outside the fleet")}
   if err=outsideGameDir(base,multi.root);err!=nil{return errors.New("loader bases must be separate from fleet storage")}
   multi.packBases=base
  }
  multi.allowLiveConsole=*allowLiveConsole
  multi.transferConfig=c
  for _,s:=range multi.servers{s.allowFiles=*allowFiles}
  for _,s:=range multi.servers{
   if err=outsideGameDir(s.dir,*path);err!=nil{return err}
   if !*syncManifest{if err=outsideGameDir(s.dir,*fleetManifest);err!=nil{return err}}
  }
  if backend=="podman" || backend=="docker"{
   image:=*imageID;if image==""{image=*fleetImage}
   if err=multi.enableContainers(backend,image,*fleetCPUs,*fleetBudget);err!=nil{return err}
  }
  if *syncManifest && *provision{multi.liveManifest=&manifestPolicy{credential:c,budget:*fleetBudget,first:*syncPortStart,last:*syncPortEnd}}
  if err=bindFleetRuntime(multi.root,backend,*selectedRuntime!="" || *fleetImage!="");err!=nil{return err}
  if *fleetTunnels!=""{if err=multi.loadTunnelProfiles(*fleetTunnels);err!=nil{return err}}
  if *providerTunnels!=""{if err=multi.loadProviderProfiles(*providerTunnels);err!=nil{return err}}
 }
 ctx,cancel:=signal.NotifyContext(context.Background(),os.Interrupt,syscall.SIGTERM)
 defer cancel()
 if multi!=nil && (len(multi.tunnelProfiles)>0 || len(multi.providerProfiles)>0){
  tunnelCtx,stop:=context.WithCancel(ctx)
  done:=make(chan struct{})
  go func(){defer close(done);multi.runTunnels(tunnelCtx)}()
  defer func(){stop();<-done}()
 }
 return serveConnector(ctx,c,native,multi,5*time.Second,dispatcher(native,multi))
}

func main() {
 if len(os.Args)>1 && os.Args[1]=="sftp-direct" {
  ctx,cancel:=signal.NotifyContext(context.Background(),os.Interrupt,syscall.SIGTERM);defer cancel()
  if err:=runDirectSFTP(ctx,os.Args[2:]);err!=nil{fmt.Fprintln(os.Stderr,err);os.Exit(1)}
  return
 }
 if len(os.Args)>1 && os.Args[1]=="loader-base" {
  ctx,cancel:=signal.NotifyContext(context.Background(),os.Interrupt,syscall.SIGTERM);defer cancel()
  if err:=runLoaderBase(ctx,os.Args[2:]);err!=nil{fmt.Fprintln(os.Stderr,err);os.Exit(1)}
  return
 }
 if len(os.Args)>1 && os.Args[1]=="tunnel" {
  ctx,cancel:=signal.NotifyContext(context.Background(),os.Interrupt,syscall.SIGTERM);defer cancel()
  if err:=runTunnel(ctx,os.Args[2:]);err!=nil{fmt.Fprintln(os.Stderr,err);os.Exit(1)}
  return
 }
 if len(os.Args)>1 && os.Args[1]=="properties" {
  if err:=editProperties(os.Args[2:]);err!=nil{fmt.Fprintln(os.Stderr,err);os.Exit(1)}
  return
 }
 if len(os.Args)>1 && os.Args[1]=="download" {
  if err:=downloadMinecraft(os.Args[2:]);err!=nil{fmt.Fprintln(os.Stderr,err);os.Exit(1)}
  return
 }
 if len(os.Args)>1 && os.Args[1]=="setup" {
  if err:=setupMinecraft(os.Args[2:]);err!=nil{fmt.Fprintln(os.Stderr,err);os.Exit(1)}
  return
 }
 if len(os.Args)>1 && os.Args[1]=="native" {
  if err:=nativeRun(os.Args[2:]); err!=nil { fmt.Fprintln(os.Stderr,err); os.Exit(1) }
  return
 }
 if err := run(); err != nil { fmt.Fprintln(os.Stderr,err); os.Exit(1) }
}
