package main

import (
 "context"
 "errors"
 "fmt"
 "net"
 "os"
 "path/filepath"
 "strings"
)

type manifestPolicy struct {
 credential config
 budget,first,last int
}
func(f *fleet) lookup(id string)(*supervisor,int){
 f.registryMu.RLock();defer f.registryMu.RUnlock()
 return f.servers[id],f.ports[id]
}

func fetchFleetManifest(c config,backend string,first,last int)([]fleetEntry,error){
 return fetchFleetManifestContext(context.Background(),c,backend,first,last)
}
func fetchFleetManifestContext(ctx context.Context,c config,backend string,first,last int)([]fleetEntry,error){
 var response struct{Entries []fleetEntry `json:"entries"`}
 if err:=callContext(ctx,c,"manifest",c.Credential,map[string]any{"node_id":c.Node,"runtime":backend},&response);err!=nil{return nil,err}
 if response.Entries==nil||len(response.Entries)>32{return nil,errors.New("invalid fleet manifest response")}
 for _,entry:=range response.Entries{
  if entry.Port<first||entry.Port>last{return nil,errors.New("reservation port outside locally allowed range")}
 }
 return response.Entries,nil
}

// A new UUID is authorized from the current authenticated reservation list,
// never from the job payload alone. Existing supervisors are not reconfigured.
// The single job worker is the only writer; console readers use lookup.
func(f *fleet) authorizeNew(ctx context.Context,j job)error{
 policy:=f.liveManifest
 if policy==nil||!f.provision{return errors.New("live authorization disabled")}
 if j.Payload.OwnerControl||j.Action!="instance.install"&&j.Action!="instance.modpack_install"&&j.Action!="instance.modpack_stage"&&j.Action!="instance.status"{return errors.New("install or inspect the new reservation before other operations")}
 if j.Payload.Runtime!=f.backend{return errors.New("reservation runtime mismatch")}
 entries,e:=fetchFleetManifestContext(ctx,policy.credential,f.backend,policy.first,policy.last)
 if e!=nil{return e}
 return f.admitManifest(ctx,entries,j.Payload,policy)
}
func(f *fleet) admitManifest(ctx context.Context,entries []fleetEntry,p jobPayload,policy *manifestPolicy)error{
 if e:=validateFleet(entries,policy.budget);e!=nil{return e}
 isolated:=f.backend=="docker"||f.backend=="podman"
 var total int64
 var target *fleetEntry
 for i:=range entries{
  entry:=&entries[i]
  if entry.Port<policy.first||entry.Port>policy.last{return errors.New("reservation outside local port range")}
  total+=int64(entry.Memory);if isolated{total+=512}
  if entry.ID==p.InstanceID{target=entry}
 }
 if total>int64(policy.budget){return errors.New("manifest exceeds local runtime budget")}
 if target==nil||target.Port!=p.Port||target.Memory!=p.Memory{return errors.New("job does not match current reservation")}
 f.registryMu.Lock();defer f.registryMu.Unlock()
 if existing:=f.servers[target.ID];existing!=nil{
  if existing.memory!=target.Memory||f.ports[target.ID]!=target.Port{return errors.New("existing reservation cannot be changed live")}
  return nil
 }
 // Existing entries are kept until restart, even if a panel row disappears.
 // This prevents allocating their resources twice without local reconciliation.
 total=0
 for id,s:=range f.servers{
  total+=int64(s.memory);if isolated{total+=512}
  if f.ports[id]==target.Port{return errors.New("port retained by another local reservation; reconcile and restart if retired")}
 }
 total+=int64(target.Memory);if isolated{total+=512}
 if len(f.servers)>=32||total>int64(policy.budget){return errors.New("local retained reservations exceed count or memory budget")}
 if retired,e:=f.retired(target.ID);e!=nil||retired{return errors.New("instance is retired or retirement state unavailable")}
 dir:=filepath.Join(f.root,target.ID)
 if _,e:=os.Lstat(dir);!os.IsNotExist(e){return errors.New("new live reservation requires an unused game directory")}
 if strings.ContainsAny(dir,":,\n\r"){return errors.New("unsupported game directory")}
 if f.directSFTPBlocked(target.ID)||f.fullRestoreBlocked(target.ID)||f.versionBlocked(target.ID){return errors.New("pending local transaction")}
 if e:=ctx.Err();e!=nil{return e}
 var listener net.ListenConfig
 l,e:=listener.Listen(ctx,"tcp",fmt.Sprintf(":%d",target.Port))
 if e!=nil{return errors.New("reserved TCP port is not currently available on node")}
 if e=l.Close();e!=nil{return e}
 // Probe is advisory: the actual runtime still owns bind-time verification.
 var backend processRuntime=nativeRuntime{}
 if isolated{
  backend=&containerRuntime{engineCLI:f.engine,image:f.containerImage,containerName:"omcp-"+target.ID,port:target.Port,memory:target.Memory+512,cpus:f.containerCPUs}
  if e=backend.requireAbsent();e!=nil{return e}
 }
 f.servers[target.ID]=&supervisor{backend:backend,dir:dir,memory:target.Memory,provision:f.provision,allowConsole:f.allowConsole,allowFiles:f.allowFiles}
 f.ports[target.ID]=target.Port
 return nil
}

