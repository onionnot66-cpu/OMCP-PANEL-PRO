package main

import (
 "context"
 "crypto/rand"
 "encoding/base64"
 "encoding/hex"
 "errors"
 "flag"
 "fmt"
 "os"
 "os/exec"
 "path/filepath"
 "strings"
 "syscall"
 "time"
)

func(f *fleet) directSFTPMarker(id string)string{return filepath.Join(f.root,".omcp-direct-sftp-"+id)}
func(f *fleet) directSFTPBlocked(id string)bool{_,e:=os.Lstat(f.directSFTPMarker(id));return !os.IsNotExist(e)}

func directSFTPKey(data []byte)(string,error){
 // Ignore an optional comment but never accept authorized_keys options.
 fields:=strings.Fields(strings.TrimSpace(string(data)))
 if len(fields)<2||fields[0]!="ssh-ed25519"||strings.ContainsAny(strings.TrimSpace(string(data)),"\r\n"){return "",errors.New("provide a single plain Ed25519 public key")}
 blob,e:=base64.StdEncoding.DecodeString(fields[1])
 if e!=nil||len(blob)!=51||string(blob[:19])!="\x00\x00\x00\x0bssh-ed25519\x00\x00\x00\x20"{return "",errors.New("invalid Ed25519 public key")}
 return fields[0]+" "+fields[1],nil
}
func directSFTPArgs(engine,image,name,nonce,game,keys string,port int)[]string{
 args:=[]string{"run","--rm","--pull=never","--name",name,"--label","org.omcp.sftp.session="+nonce,"--user","0:0"}
 if engine=="podman"{args=append(args,"--userns=host","--http-proxy=false")}
 return append(args,"--cap-drop=ALL","--cap-add=SYS_CHROOT","--cap-add=SETUID","--cap-add=SETGID",
  "--cap-add=CHOWN","--cap-add=DAC_OVERRIDE","--cap-add=FOWNER","--cap-add=KILL",
  "--security-opt=no-new-privileges","--read-only","--pids-limit=64","--memory=128m","--memory-swap=256m","--cpus=1",
  "--tmpfs","/run:rw,nosuid,nodev,noexec,size=16m","--tmpfs","/tmp:rw,nosuid,nodev,noexec,size=16m",
  "--network=bridge","--publish",fmt.Sprintf("127.0.0.1:%d:2222/tcp",port),
  "--volume",game+":/jail/server:rw,Z","--volume",keys+":/omcp-keys:ro,Z",
  "--entrypoint","/usr/local/bin/omcp-direct-sftp",image)
}
func cleanupDirectSFTP(engine engineCLI,name,nonce string)error{
 ctx,cancel:=context.WithTimeout(context.Background(),20*time.Second);defer cancel()
 out,e:=engine.cmd(ctx,"ps","--all","--no-trunc","--filter","label=org.omcp.sftp.session="+nonce,"--format","{{.ID}}").Output()
 if e!=nil{return errors.New("could not verify direct SFTP session")}
 id:=strings.TrimSpace(string(out))
 if id!=""{
  if !containerID.MatchString(id){return errors.New("ambiguous direct SFTP container; reconcile locally")}
  if e=engine.cmd(ctx,"rm","--force",id).Run();e!=nil{return errors.New("could not remove direct SFTP session")}
 }
 r:=containerRuntime{engineCLI:engine,containerName:name}
 return r.requireAbsent()
}
func runDirectSFTP(parent context.Context,args []string)error{
 flags:=flag.NewFlagSet("sftp-direct",flag.ContinueOnError)
 root:=flags.String("fleet-root","","private existing fleet root")
 instance:=flags.String("instance","","server reservation UUID")
 runtime:=flags.String("runtime","","existing rootless docker or podman runtime")
 image:=flags.String("image","","approved local direct SFTP image ID")
 port:=flags.Int("port",2223,"loopback SFTP listener port")
 publicKey:=flags.String("public-key","","private file containing authorized Ed25519 public key")
 hostKey:=flags.String("host-key","","private Ed25519 SSH host key")
 minutes:=flags.Int("minutes",60,"session duration limit in minutes (1-1440)")
 reconcile:=flags.Bool("reconcile",false,"clear stale guard only when exact game and SFTP containers are absent")
 if e:=flags.Parse(args);e!=nil{return e}
 if flags.NArg()!=0||!instanceIDPattern.MatchString(*instance)||*root==""||(*runtime!="docker"&&*runtime!="podman")||*port<1024||*port>65535||*minutes<1||*minutes>1440{return errors.New("provide an isolated fleet, instance UUID, runtime, image and valid session limits")}
 // The existing fleet lock prevents a second connector/native supervisor from
 // opening or modifying any game while this operator maintenance session runs.
 f,e:=openFleetEntries(*root,[]fleetEntry{{ID:*instance,Memory:128,Port:1024}},128,false,false,false)
 if e!=nil{return e};defer f.close()
 stored,e:=readPrivateFile(filepath.Join(f.root,".omcp-runtime"),64)
 if e!=nil||string(stored)!=*runtime+"\n"{return errors.New("recorded fleet runtime must match the isolated runtime")}
 game:=f.servers[*instance].dir
 st,e:=os.Lstat(game)
 if e!=nil||!st.IsDir()||st.Mode().Perm()&0077!=0||st.Sys().(*syscall.Stat_t).Uid!=uint32(os.Geteuid()){return errors.New("expected an existing private game directory owned by connector")}
 if retired,e:=f.retired(*instance);e!=nil||retired{return errors.New("instance retired or retirement state unavailable")}
 if f.versionBlocked(*instance)||f.fullRestoreBlocked(*instance){return errors.New("reconcile pending game transaction before direct SFTP")}
 engine,e:=checkContainerRuntime(*runtime,*image,1);if e!=nil{return e};defer engine.close()
 name:="omcp-sftp-"+*instance
 gameRuntime:=containerRuntime{engineCLI:engine,containerName:"omcp-"+*instance}
 sftpRuntime:=containerRuntime{engineCLI:engine,containerName:name}
 if e=gameRuntime.requireAbsent();e!=nil{return e}
 if e=sftpRuntime.requireAbsent();e!=nil{return errors.New("an SFTP container already exists; verify and stop it locally")}
 marker:=f.directSFTPMarker(*instance)
 if *reconcile{
  b,e:=readPrivateFile(marker,128)
  if os.IsNotExist(e){return nil}
  if e!=nil||len(strings.TrimSpace(string(b)))!=32{return errors.New("invalid direct SFTP guard; reconcile locally")}
  if e=os.Remove(marker);e!=nil{return e};return syncDirectory(f.root)
 }
 if f.directSFTPBlocked(*instance){return errors.New("stale SFTP guard; use --reconcile after verifying all containers stopped")}
 if e=privateProviderFile(f.root,*publicKey);e!=nil{return e}
 if e=privateProviderFile(f.root,*hostKey);e!=nil{return e}
 pub,e:=readPrivateFile(*publicKey,4096);if e!=nil{return e}
 key,e:=directSFTPKey(pub);if e!=nil{return e}
 secret,e:=readPrivateFile(*hostKey,16384);if e!=nil{return e}
 home,e:=os.UserHomeDir();if e!=nil{return e}
 keys,e:=os.MkdirTemp(filepath.Join(home,".omcp-connect"),".sftp-keys-");if e!=nil{return e};defer os.RemoveAll(keys)
 if outsideGameDir(f.root,keys)!=nil||strings.ContainsAny(game+keys,":,\r\n"){return errors.New("private key staging or mount paths are unsafe")}
 if e=os.WriteFile(filepath.Join(keys,"authorized_keys"),[]byte("restrict,command=\"internal-sftp -d /server -u 0077 -P symlink,hardlink,setstat,fsetstat,lsetstat\" "+key+"\n"),0600);e!=nil{return e}
 keyfile:=filepath.Join(keys,"host_key")
 if e=os.WriteFile(keyfile,secret,0600);e!=nil{return e}
 sshkeygen,e:=exec.LookPath("ssh-keygen");if e!=nil{return errors.New("OpenSSH ssh-keygen required")}
 checkCtx,cancel:=context.WithTimeout(parent,10*time.Second)
 hostPub,e:=exec.CommandContext(checkCtx,sshkeygen,"-y","-P","","-f",keyfile).Output();cancel()
 if e!=nil{return errors.New("host key must be unencrypted Ed25519")}
 if _,e=directSFTPKey(hostPub);e!=nil{return e}
 var random [16]byte
 if _,e=rand.Read(random[:]);e!=nil{return e}
 nonce:=hex.EncodeToString(random[:])
 guard,e:=os.OpenFile(marker,os.O_WRONLY|os.O_CREATE|os.O_EXCL,0600);if e!=nil{return e}
 if _,e=guard.WriteString(nonce+"\n");e==nil{e=guard.Sync()};ce:=guard.Close()
 if e!=nil{return e};if ce!=nil{return ce};if e=syncDirectory(f.root);e!=nil{return e}
 ctx,stop:=context.WithTimeout(parent,time.Duration(*minutes)*time.Minute);defer stop()
 fmt.Printf("Starting key-only isolated SFTP maintenance listener on 127.0.0.1:%d (user root inside the rootless container). Verify host key and readiness before connecting.\n",*port)
 cmd:=engine.cmd(ctx,directSFTPArgs(*runtime,*image,name,nonce,game,keys,*port)...)
 cmd.Stdout=os.Stdout;cmd.Stderr=os.Stderr
 runErr:=cmd.Run()
 if e=cleanupDirectSFTP(engine,name,nonce);e!=nil{return e}
 if e=os.Remove(marker);e!=nil{return e};if e=syncDirectory(f.root);e!=nil{return e}
 if ctx.Err()!=nil{return nil}
 return runErr
}
