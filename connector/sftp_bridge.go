package main

import (
 "context"
 "crypto/sha256"
 "encoding/hex"
 "errors"
 "fmt"
 "io"
 "os"
 "os/user"
 "path/filepath"
 "regexp"
 "strconv"
 "strings"
 "syscall"
)

const sftpBase="/var/lib/omcp-sftp"
const sftpArchiveLimit=worldBytes+8*1024*1024
var sftpArchiveName=regexp.MustCompile("^[A-Za-z0-9][A-Za-z0-9_-]{0,47}\\.zip$")

func sftpAccount(id string)string{
 if !instanceIDPattern.MatchString(id){return ""}
 return "omcpsftp_"+strings.ReplaceAll(id,"-","")[:20]
}
func sftpDirectory(path string,owner uint32,rootControlled bool)error{
 st,e:=os.Lstat(path);if e!=nil{return e}
 raw,ok:=st.Sys().(*syscall.Stat_t)
 if !ok||!st.IsDir()||raw.Uid!=owner{return errors.New("unexpected SFTP directory ownership or type")}
 if rootControlled&&st.Mode().Perm()&0022!=0{return errors.New("SFTP parent is writable by others")}
 if !rootControlled&&st.Mode().Perm()&0007!=0{return errors.New("SFTP staging directory must not be accessible to other local accounts")}
 return nil
}
func sftpPaths(id string)(incoming,outgoing string,uid uint32,err error){
 account:=sftpAccount(id);if account==""{err=errors.New("invalid instance account");return}
 u,e:=user.Lookup(account);if e!=nil{err=errors.New("dedicated SFTP account missing");return}
 n,e:=strconv.ParseUint(u.Uid,10,32);if e!=nil||n==0||n==uint64(os.Geteuid()){err=errors.New("SFTP account must use a distinct non-root UID");return}
 uid=uint32(n)
 jail:=filepath.Join(sftpBase,account)
 for _,p:=range []string{"/var","/var/lib",sftpBase,jail}{if e=sftpDirectory(p,0,true);e!=nil{err=e;return}}
 incoming=filepath.Join(jail,"incoming");outgoing=filepath.Join(jail,"outgoing")
 if e=sftpDirectory(incoming,uid,false);e!=nil{err=e;return}
 if e=sftpDirectory(outgoing,0,false);e!=nil{err=e;return}
 return
}
func importSftpWorld(ctx context.Context,game,spool,incoming,filename,target,expected string,uid uint32)error{
 if !sftpArchiveName.MatchString(filename)||!validWorldName(target)||!worldDigest.MatchString(expected){return errors.New("invalid SFTP archive, world name or digest")}
 dest:=filepath.Join(game,target)
 if _,e:=os.Lstat(dest);!os.IsNotExist(e){return errors.New("destination exists; import never overwrites")}
 src,st,e:=openWorldRegular(filepath.Join(incoming,filename),sftpArchiveLimit);if e!=nil{return e};defer src.Close()
 raw,ok:=st.Sys().(*syscall.Stat_t);if !ok||raw.Uid!=uid||st.Size()<1{return errors.New("unexpected archive owner or size")}
 tmp,e:=os.CreateTemp(spool,".sftp-import-");if e!=nil{return e};defer os.Remove(tmp.Name());defer tmp.Close()
 h:=sha256.New()
 n,e:=io.Copy(io.MultiWriter(tmp,h),io.LimitReader(worldContextReader{ctx,src},sftpArchiveLimit+1))
 if e!=nil{return e}
 if n!=st.Size()||n>sftpArchiveLimit||hex.EncodeToString(h.Sum(nil))!=expected{return errors.New("SFTP archive changed or checksum mismatch")}
 stage,e:=os.MkdirTemp(game,".omcp-world-");if e!=nil{return e};defer os.RemoveAll(stage)
 if e=extractWorldZIP(ctx,tmp,n,stage);e!=nil{return e}
 if e=ctx.Err();e!=nil{return e}
 if _,e=os.Lstat(dest);!os.IsNotExist(e){return errors.New("destination appeared; import refused")}
 if e=os.Rename(stage,dest);e!=nil{return e}
 return syncDirectory(game)
}
func exportSftpBackup(ctx context.Context,backups,outgoing,id,expected,jobID string)error{
 if !instanceIDPattern.MatchString(id)||!instanceIDPattern.MatchString(jobID)||!worldDigest.MatchString(expected){return errors.New("invalid SFTP export selection")}
 list,e:=listWorldBackups(backups);if e!=nil{return e}
 var selected *worldBackup
 for i:=range list{if list[i].ID==id&&list[i].SHA256==expected{selected=&list[i];break}}
 if selected==nil{return errors.New("backup receipt not found")}
 dir,e:=os.Open(outgoing);if e!=nil{return e}
 names,e:=dir.Readdirnames(5);dir.Close()
 if e!=nil&&e!=io.EOF{return e}
 if len(names)>=5{return errors.New("SFTP export directory full; operator must archive previous exports")}
 dest:=filepath.Join(outgoing,jobID+".zip")
 if _,e=os.Lstat(dest);!os.IsNotExist(e){return errors.New("export destination already exists")}
 f,st,e:=openWorldRegular(filepath.Join(backups,id+".zip"),sftpArchiveLimit);if e!=nil{return e};defer f.Close()
 tmp,e:=os.CreateTemp(outgoing,".omcp-export-");if e!=nil{return e};defer os.Remove(tmp.Name())
 h:=sha256.New()
 n,e:=io.Copy(io.MultiWriter(tmp,h),io.LimitReader(worldContextReader{ctx,f},sftpArchiveLimit+1))
 if e==nil&&(n!=st.Size()||n!=selected.Bytes||hex.EncodeToString(h.Sum(nil))!=expected){e=errors.New("backup digest or size mismatch")}
 if e==nil{e=tmp.Sync()};ce:=tmp.Close();if e!=nil{return e};if ce!=nil{return ce}
 if e=ctx.Err();e!=nil{return e}
 // The root operator installs a named SFTP read ACL, masked until this chmod.
 if e=os.Chmod(tmp.Name(),0640);e!=nil{return e}
 if e=os.Link(tmp.Name(),dest);e!=nil{return e}
 if e=os.Remove(tmp.Name());e!=nil{return e}
 return syncDirectory(outgoing)
}
func(f *fleet) sftpWorld(ctx context.Context,s *supervisor,j job)(bool,string){
 if !f.allowSftpBridge{return false,"local SFTP world transfer bridge is disabled"}
 p:=j.Payload
 incoming,outgoing,uid,e:=sftpPaths(p.InstanceID);if e!=nil{return false,e.Error()}
 switch j.Action{
 case "instance.world_sftp_import":
  if e=importSftpWorld(ctx,s.dir,f.root,incoming,p.File,p.World,p.TransferSHA256,uid);e!=nil{return false,e.Error()}
  return true,"verified SFTP archive imported into a new world"
 case "instance.world_sftp_export":
  backups,e:=f.backupDirectory(p.InstanceID);if e!=nil{return false,e.Error()}
  if e=exportSftpBackup(ctx,backups,outgoing,p.BackupID,p.BackupSHA256,j.ID);e!=nil{return false,e.Error()}
  return true,fmt.Sprintf("verified SFTP export: /outgoing/%s.zip",j.ID)
 }
 return false,"unsupported SFTP action"
}
