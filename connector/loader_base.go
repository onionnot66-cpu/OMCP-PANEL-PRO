package main

import (
 "archive/zip"
 "context"
 "crypto/sha256"
 "encoding/hex"
 "encoding/json"
 "errors"
 "flag"
 "fmt"
 "io"
 "os"
 "path/filepath"
 "syscall"
)

const fabricLauncherLimit=32*1024*1024

func privateBaseDir(path string)error{
 st,e:=os.Lstat(path)
 if e!=nil{return e}
 raw,ok:=st.Sys().(*syscall.Stat_t)
 if !ok||!st.IsDir()||st.Mode().Perm()&0077!=0||raw.Uid!=uint32(os.Geteuid()){return errors.New("loader base directory must be private and owned by operator")}
 return nil
}

func fabricBase(ctx context.Context,root,mc,loader,installer,expected,image string)error{
 if len(mc)>32||!releaseVersion.MatchString(mc)||!loaderRelease.MatchString(loader)||!loaderRelease.MatchString(installer)||!worldDigest.MatchString(expected)||!localImageID.MatchString(image){return errors.New("exact releases, independently approved launcher SHA-256 and local image ID required")}
 if !filepath.IsAbs(root)||filepath.Clean(root)!=root{return errors.New("canonical absolute base root required")}
 resolved,e:=filepath.EvalSymlinks(root);if e!=nil||resolved!=root{return errors.New("base root must not contain symlinks")}
 if e=privateBaseDir(root);e!=nil{return e}
 dir:=root
 for _,part:=range []string{"fabric",mc}{
  dir=filepath.Join(dir,part)
  if e=os.Mkdir(dir,0700);e!=nil&&!os.IsExist(e){return e}
  if e=privateBaseDir(dir);e!=nil{return e}
 }
 stem:=filepath.Join(dir,loader)
 for _,p:=range []string{stem+".zip",stem+".json"}{
  if _,e=os.Lstat(p);!os.IsNotExist(e){return errors.New("loader base already exists; no overwrite")}
 }
 body,e:=fetchDownload(ctx,"https://meta.fabricmc.net/v2/versions/loader/"+mc+"/"+loader+"/"+installer+"/server/jar")
 if e!=nil{return e};defer body.Close()
 launcher,e:=os.CreateTemp(dir,".launcher-");if e!=nil{return e};defer os.Remove(launcher.Name());defer launcher.Close()
 hash:=sha256.New()
 n,e:=io.Copy(io.MultiWriter(launcher,hash),io.LimitReader(worldContextReader{ctx,body},fabricLauncherLimit+1))
 if e!=nil{return e}
 if n<1||n>fabricLauncherLimit||hex.EncodeToString(hash.Sum(nil))!=expected{return errors.New("Fabric launcher digest or size mismatch")}
 z,e:=zip.NewReader(launcher,n);if e!=nil{return errors.New("launcher is not a valid JAR")}
 found:=false
 for _,f:=range z.File{if f.Name=="META-INF/MANIFEST.MF"&&f.Mode().IsRegular(){found=true;break}}
 if !found{return errors.New("launcher manifest missing")}
 out,e:=os.CreateTemp(dir,".base-");if e!=nil{return e};defer os.Remove(out.Name());defer out.Close()
 sum:=sha256.New()
 zw:=zip.NewWriter(io.MultiWriter(out,sum))
 w,e:=zw.CreateHeader(&zip.FileHeader{Name:"server.jar",Method:zip.Store});if e!=nil{return e}
 if _,e=io.Copy(w,io.NewSectionReader(launcher,0,n));e!=nil{return e}
 if e=zw.Close();e!=nil{return e}
 if e=out.Sync();e!=nil{return e}
 if e=out.Close();e!=nil{return e}
 data,e:=json.Marshal(packBase{SHA256:hex.EncodeToString(sum.Sum(nil)),Image:image,Launch:"jar"});if e!=nil{return e}
 meta,e:=os.CreateTemp(dir,".profile-");if e!=nil{return e};defer os.Remove(meta.Name())
 if _,e=meta.Write(data);e==nil{e=meta.Sync()};ce:=meta.Close();if e!=nil{return e};if ce!=nil{return ce}
 if e=ctx.Err();e!=nil{return e}
 if e=os.Link(out.Name(),stem+".zip");e!=nil{return e}
 if e=os.Remove(out.Name());e!=nil{return e}
 if e=os.Link(meta.Name(),stem+".json");e!=nil{return e}
 if e=os.Remove(meta.Name());e!=nil{return e}
 return syncDirectory(dir)
}
func runLoaderBase(ctx context.Context,args []string)error{
 fs:=flag.NewFlagSet("loader-base",flag.ContinueOnError)
 family:=fs.String("family","fabric","fabric, forge, neoforge or quilt")
 engine:=fs.String("engine","podman","rootless installer engine for non-Fabric builds")
 root:=fs.String("root","","private loader base directory")
 mc:=fs.String("minecraft","","exact Minecraft version")
 loader:=fs.String("loader","","exact Fabric loader version")
 installer:=fs.String("installer","","exact Fabric installer version")
 sha:=fs.String("sha256","","independently approved SHA-256 of official generated launcher")
 image:=fs.String("image","","approved local Java image ID")
 if e:=fs.Parse(args);e!=nil{return e}
 if fs.NArg()!=0||os.Geteuid()==0{return errors.New("run as dedicated non-root connector operator")}
 if *family=="fabric"{
  if e:=fabricBase(ctx,*root,*mc,*loader,*installer,*sha,*image);e!=nil{return e}
 }else{if e:=buildLoaderBase(ctx,*root,*family,*mc,*loader,*installer,*sha,*image,*engine);e!=nil{return e}}
 fmt.Println("Approved loader base ZIP and profile created. Minecraft itself was not started.")
 return nil
}
