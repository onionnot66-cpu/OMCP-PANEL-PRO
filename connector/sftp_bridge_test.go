package main

import (
 "context"
 "crypto/sha256"
 "encoding/hex"
 "os"
 "path/filepath"
 "strings"
 "testing"
)
func TestSftpArchiveExchange(t *testing.T){
 ctx:=context.Background()
 game,spool,incoming,outgoing,backups:=t.TempDir(),t.TempDir(),t.TempDir(),t.TempDir(),t.TempDir()
 source:=filepath.Join(game,"world")
 if e:=os.Mkdir(source,0700);e!=nil{t.Fatal(e)}
 if e:=os.WriteFile(filepath.Join(source,"level.dat"),[]byte("world fixture"),0600);e!=nil{t.Fatal(e)}
 id:="aaaaaaaa-aaaa-4aaa-aaaa-aaaaaaaaaaaa"
 if sftpAccount(id)!="omcpsftp_aaaaaaaaaaaa4aaaaaaa"{t.Fatal(sftpAccount(id))}
 backup,e:=createWorldBackup(ctx,backups,source,"world",id);if e!=nil{t.Fatal(e)}
 job:="bbbbbbbb-bbbb-4bbb-bbbb-bbbbbbbbbbbb"
 if e=exportSftpBackup(ctx,backups,outgoing,id,backup.SHA256,job);e!=nil{t.Fatal(e)}
 data,e:=os.ReadFile(filepath.Join(outgoing,job+".zip"));if e!=nil{t.Fatal(e)}
 h:=sha256.Sum256(data)
 if hex.EncodeToString(h[:])!=backup.SHA256{t.Fatal("export checksum differs")}
 if e=os.WriteFile(filepath.Join(incoming,"world.zip"),data,0600);e!=nil{t.Fatal(e)}
 uid:=uint32(os.Geteuid())
 if e=importSftpWorld(ctx,game,spool,incoming,"world.zip","imported",strings.Repeat("0",64),uid);e==nil{t.Fatal("bad digest accepted")}
 if e=importSftpWorld(ctx,game,spool,incoming,"world.zip","imported",backup.SHA256,uid);e!=nil{t.Fatal(e)}
 if b,e:=os.ReadFile(filepath.Join(game,"imported","level.dat"));e!=nil||string(b)!="world fixture"{t.Fatal("import mismatch")}
 if e=importSftpWorld(ctx,game,spool,incoming,"world.zip","imported",backup.SHA256,uid);e==nil{t.Fatal("overwrite accepted")}
 if e=os.Symlink(filepath.Join(incoming,"world.zip"),filepath.Join(incoming,"link.zip"));e!=nil{t.Fatal(e)}
 if e=importSftpWorld(ctx,game,spool,incoming,"link.zip","linked",backup.SHA256,uid);e==nil{t.Fatal("symlink accepted")}
}
