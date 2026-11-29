package main

import (
 "archive/zip"
 "context"
 "crypto/sha256"
 "encoding/hex"
 "encoding/json"
 "errors"
 "io"
 "os"
 "path/filepath"
 "sort"
 "strings"
 "syscall"
 "unicode"
 "unicode/utf8"
)

const fullBackupBytes int64=4*1024*1024*1024
const fullArchiveBytes int64=fullBackupBytes+256*1024*1024
const fullBackupEntries=100000

type fullBackup struct {
 ID string `json:"id"`
 Instance string `json:"instance_id"`
 Software string `json:"software"`
 Version string `json:"version"`
 Runtime string `json:"runtime"`
 Port int `json:"port"`
 SHA256 string `json:"sha256"`
 Bytes int64 `json:"bytes"`
}

func validFullPath(name string)bool{
 if len(name)==0||len(name)>512||!utf8.ValidString(name)||strings.ContainsAny(name,"\\:")||!filepath.IsLocal(name){return false}
 for _,r:=range name{if unicode.IsControl(r){return false}}
 for _,part:=range strings.Split(name,"/"){if part==""||part=="."||part==".."||len(part)>255{return false}}
 return true
}
func writeFullZIP(ctx context.Context,source string,out io.Writer)error{
 z:=zip.NewWriter(out)
 var total int64
 count:=0
 e:=filepath.WalkDir(source,func(path string,d os.DirEntry,e error)error{
  if e!=nil{return e};if e=ctx.Err();e!=nil{return e}
  rel,e:=filepath.Rel(source,path);if e!=nil{return e};if rel=="."{return nil}
  rel=filepath.ToSlash(rel);count++
  if count>fullBackupEntries||!validFullPath(rel){return errors.New("server archive path or entry limit exceeded")}
  if d.Type()&os.ModeSymlink!=0{return errors.New("server contains symlink; snapshot refused")}
  h:=&zip.FileHeader{Name:rel,Method:zip.Store}
  if d.IsDir(){h.Name+="/";h.SetMode(os.ModeDir|0700);_,e=z.CreateHeader(h);return e}
  f,st,e:=openWorldRegular(path,fullBackupBytes-total);if e!=nil{return e};defer f.Close()
  h.SetMode(0600|st.Mode().Perm()&0100)
  w,e:=z.CreateHeader(h);if e!=nil{return e}
  n,e:=io.Copy(w,io.LimitReader(worldContextReader{ctx,f},st.Size()+1));if e!=nil{return e}
  if n!=st.Size(){return errors.New("server file changed during backup")}
  total+=n;return nil
 })
 if e!=nil{_ = z.Close();return e};return z.Close()
}
func extractFullZIP(ctx context.Context,r io.ReaderAt,size int64,stage string)error{
 if size<1||size>fullArchiveBytes{return errors.New("invalid server archive size")}
 z,e:=zip.NewReader(r,size);if e!=nil{return e}
 if len(z.File)>fullBackupEntries{return errors.New("too many entries")}
 seen:=map[string]bool{};var total uint64
 for _,entry:=range z.File{
  name:=strings.TrimSuffix(entry.Name,"/")
  if !validFullPath(name)||seen[name]{return errors.New("unsafe or duplicate archive entry")}
  seen[name]=true
  if !entry.FileInfo().IsDir()&&!entry.Mode().IsRegular(){return errors.New("unsupported archive type")}
  if entry.UncompressedSize64>uint64(fullBackupBytes)-total{return errors.New("expanded server exceeds limit")}
  total+=entry.UncompressedSize64
 }
 for _,entry:=range z.File{
  if e=ctx.Err();e!=nil{return e}
  dest:=filepath.Join(stage,strings.TrimSuffix(entry.Name,"/"))
  if entry.FileInfo().IsDir(){if e=os.MkdirAll(dest,0700);e!=nil{return e};continue}
  if e=os.MkdirAll(filepath.Dir(dest),0700);e!=nil{return e}
  f,e:=os.OpenFile(dest,os.O_WRONLY|os.O_CREATE|os.O_EXCL,0600|entry.Mode().Perm()&0100);if e!=nil{return e}
  body,e:=entry.Open();if e!=nil{f.Close();return e}
  n,e:=io.Copy(f,io.LimitReader(worldContextReader{ctx,body},int64(entry.UncompressedSize64)+1));body.Close()
  if e==nil&&n!=int64(entry.UncompressedSize64){e=errors.New("archive size mismatch")}
  if e==nil{e=f.Sync()};ce:=f.Close();if e!=nil{return e};if ce!=nil{return ce}
 }
 return nil
}
func(f *fleet) fullRestoreMarker(id string)string{return filepath.Join(f.root,".omcp-full-restore-pending-"+id)}
func(f *fleet) fullRestoreBlocked(id string)bool{_,e:=os.Lstat(f.fullRestoreMarker(id));return !os.IsNotExist(e)}
func(f *fleet) fullBackupDir(id string)(string,error){
 if !instanceIDPattern.MatchString(id){return "",errors.New("invalid instance")}
 p:=filepath.Join(f.root,".omcp-full-backups-"+id)
 if e:=os.Mkdir(p,0700);e!=nil&&!os.IsExist(e){return "",e}
 st,e:=os.Lstat(p);if e!=nil{return "",e}
 raw,ok:=st.Sys().(*syscall.Stat_t)
 if !ok||!st.IsDir()||st.Mode().Perm()&0077!=0||raw.Uid!=uint32(os.Geteuid()){return "",errors.New("unsafe snapshot directory")}
 return p,nil
}
func listFullBackups(dir,instance string)([]fullBackup,error){
 d,e:=os.Open(dir);if e!=nil{return nil,e};defer d.Close()
 names,e:=d.Readdirnames(32);if e!=nil&&e!=io.EOF{return nil,e}
 if len(names)>=32{return nil,errors.New("snapshot storage needs operator reconciliation")}
 out:=[]fullBackup{}
 for _,name:=range names{
  id:=strings.TrimSuffix(name,".json")
  if !strings.HasSuffix(name,".json")||!instanceIDPattern.MatchString(id){continue}
  b,e:=readPrivateFile(filepath.Join(dir,name),4096);if e!=nil{return nil,e}
  var item fullBackup
  if json.Unmarshal(b,&item)!=nil||item.ID!=id||item.Instance!=instance||!worldDigest.MatchString(item.SHA256)||item.Bytes<1||item.Bytes>fullArchiveBytes{return nil,errors.New("invalid snapshot receipt")}
  a,st,e:=openWorldRegular(filepath.Join(dir,id+".zip"),fullArchiveBytes);if e!=nil{return nil,e};a.Close()
  if st.Size()!=item.Bytes{return nil,errors.New("snapshot size changed")}
  out=append(out,item)
 }
 sort.Slice(out,func(i,j int)bool{return out[i].ID<out[j].ID})
 return out,nil
}
func createFullBackup(ctx context.Context,dir,source string,item fullBackup)(fullBackup,error){
 if !instanceIDPattern.MatchString(item.ID){return item,errors.New("invalid backup ID")}
 current,e:=listFullBackups(dir,item.Instance);if e!=nil{return item,e}
 physical,e:=filepath.Glob(filepath.Join(dir,"*.zip"));if e!=nil{return item,e}
 if len(current)>=3||len(physical)>=3{return item,errors.New("three full snapshots retained; reconcile storage locally")}
 tmp,e:=os.CreateTemp(dir,".archive-");if e!=nil{return item,e};defer os.Remove(tmp.Name())
 hash:=sha256.New()
 e=writeFullZIP(ctx,source,io.MultiWriter(tmp,hash))
 if e==nil{e=tmp.Sync()}
 st,se:=tmp.Stat();ce:=tmp.Close()
 if e!=nil{return item,e};if se!=nil{return item,se};if ce!=nil{return item,ce}
 if st.Size()<1||st.Size()>fullArchiveBytes{return item,errors.New("invalid archive size")}
 item.Bytes=st.Size();item.SHA256=hex.EncodeToString(hash.Sum(nil))
 b,e:=json.Marshal(item);if e!=nil{return item,e}
 meta,e:=os.CreateTemp(dir,".receipt-");if e!=nil{return item,e};defer os.Remove(meta.Name())
 if _,e=meta.Write(b);e==nil{e=meta.Sync()};ce=meta.Close()
 if e!=nil{return item,e};if ce!=nil{return item,ce};if e=ctx.Err();e!=nil{return item,e}
 archive:=filepath.Join(dir,item.ID+".zip")
 if e=os.Link(tmp.Name(),archive);e!=nil{return item,e}
 if e=os.Remove(tmp.Name());e!=nil{return item,e}
 if e=os.Link(meta.Name(),filepath.Join(dir,item.ID+".json"));e!=nil{_ = os.Remove(archive);return item,e}
 if e=os.Remove(meta.Name());e!=nil{return item,e}
 return item,syncDirectory(dir)
}
func(f *fleet) restoreFullBackup(ctx context.Context,s *supervisor,dir string,j job)error{
 p:=j.Payload
 if !instanceIDPattern.MatchString(p.BackupID)||!worldDigest.MatchString(p.BackupSHA256){return errors.New("invalid snapshot selection")}
 items,e:=listFullBackups(dir,p.InstanceID);if e!=nil{return e}
 var chosen *fullBackup
 for i:=range items{if items[i].ID==p.BackupID&&items[i].SHA256==p.BackupSHA256{chosen=&items[i];break}}
 if chosen==nil||chosen.Software!=p.Software||chosen.Version!=p.Version||chosen.Runtime!=f.backend||chosen.Port!=p.Port{return errors.New("snapshot does not match current reservation")}
 rollback:=filepath.Join(f.root,".omcp-full-rollback-"+p.InstanceID)
 if _,e=os.Lstat(rollback);!os.IsNotExist(e){return errors.New("previous rollback directory must be archived locally before another restore")}
 a,st,e:=openWorldRegular(filepath.Join(dir,chosen.ID+".zip"),fullArchiveBytes);if e!=nil{return e};defer a.Close()
 h:=sha256.New();if _,e=io.Copy(h,worldContextReader{ctx,a});e!=nil{return e}
 if hex.EncodeToString(h.Sum(nil))!=chosen.SHA256||st.Size()!=chosen.Bytes{return errors.New("snapshot checksum mismatch")}
 stage,e:=os.MkdirTemp(f.root,".omcp-full-stage-"+p.InstanceID+"-");if e!=nil{return e};defer os.RemoveAll(stage)
 if e=extractFullZIP(ctx,a,st.Size(),stage);e!=nil{return e}
 properties,info,e:=openWorldRegular(filepath.Join(stage,"server.properties"),256*1024)
 if e!=nil{return e}
 data,e:=io.ReadAll(io.LimitReader(properties,info.Size()+1));properties.Close()
 if e!=nil||!matchesFleetPort(string(data),p.Port){return errors.New("snapshot server port does not match reservation")}
 if e=syncDirectory(stage);e!=nil{return e}
 if e=ctx.Err();e!=nil{return e}
 marker:=f.fullRestoreMarker(p.InstanceID)
 guard,e:=os.OpenFile(marker,os.O_WRONLY|os.O_CREATE|os.O_EXCL,0600);if e!=nil{return e}
 if _,e=guard.WriteString(j.ID+"\n"+stage+"\n"+rollback+"\n");e==nil{e=guard.Sync()};ce:=guard.Close()
 if e!=nil{return e};if ce!=nil{return ce};if e=syncDirectory(f.root);e!=nil{return e}
 // After the durable guard, finish the directory transaction even if the job
 // lease is cancelled. On failure leave the guard for manual reconciliation.
 if e=os.Rename(s.dir,rollback);e!=nil{return e}
 if e=syncDirectory(f.root);e!=nil{return e}
 if e=os.Rename(stage,s.dir);e!=nil{
  if re:=os.Rename(rollback,s.dir);re!=nil{return errors.New("restore and rollback failed; guard retained")}
  return e
 }
 if e=syncDirectory(f.root);e!=nil{return e}
 if e=os.Remove(marker);e!=nil{return e}
 return syncDirectory(f.root)
}
func(f *fleet) fullBackupJob(ctx context.Context,s *supervisor,j job)(bool,string){
 if !f.allowWorlds||(f.backend!="docker"&&f.backend!="podman"){return false,"full snapshots require local isolated world manager opt-in"}
 if s.running(){return false,"stop server before snapshot operations"}
 if e:=s.backend.requireAbsent();e!=nil{return false,e.Error()}
 p:=j.Payload
 dir,e:=f.fullBackupDir(p.InstanceID);if e!=nil{return false,e.Error()}
 var result any
 switch j.Action{
 case "instance.world_full_backup_list":result,e=listFullBackups(dir,p.InstanceID)
 case "instance.world_full_backup":
  st,err:=os.Lstat(s.dir);if err!=nil||!st.IsDir(){return false,"server directory missing"}
  result,e=createFullBackup(ctx,dir,s.dir,fullBackup{ID:j.ID,Instance:p.InstanceID,Software:p.Software,Version:p.Version,Runtime:f.backend,Port:p.Port})
 case "instance.world_full_restore":
  e=f.restoreFullBackup(ctx,s,dir,j)
  result=map[string]string{"restored":p.BackupID,"previous":"retained in local rollback directory"}
 default:return false,"unknown snapshot action"
 }
 if e!=nil{return false,e.Error()}
 b,e:=json.Marshal(result);if e!=nil||len(b)>4096{return false,"snapshot result exceeds limit"}
 return true,string(b)
}
