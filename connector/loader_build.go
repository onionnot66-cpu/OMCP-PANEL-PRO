package main

import (
 "archive/zip"
 "context"
 "crypto/rand"
 "crypto/sha256"
 "encoding/hex"
 "encoding/json"
 "errors"
 "fmt"
 "io"
 "os"
 "path/filepath"
 "strings"
 "time"
)

type loaderBuildPlan struct{
 url,launch string
 args []string
}

func makeLoaderPlan(family,mc,loader,installer string)(loaderBuildPlan,error){
 if len(mc)>32||!releaseVersion.MatchString(mc)||!loaderRelease.MatchString(loader){return loaderBuildPlan{},errors.New("exact Minecraft and loader release required")}
 switch family{
 case "forge":
  v:=mc+"-"+loader
  return loaderBuildPlan{"https://maven.minecraftforge.net/net/minecraftforge/forge/"+v+"/forge-"+v+"-installer.jar","forge_args",[]string{"--installServer"}},nil
 case "neoforge":
  parts:=strings.Split(mc,".")
  prefix:=mc+"."
  if parts[0]=="1"{
   if len(parts)==2{prefix=parts[1]+".0."}else if len(parts)==3{prefix=parts[1]+"."+parts[2]+"."}else{return loaderBuildPlan{},errors.New("unsupported NeoForge Minecraft release")}
  }
  if !strings.HasPrefix(loader,prefix){return loaderBuildPlan{},errors.New("NeoForge loader does not match Minecraft release")}
  return loaderBuildPlan{"https://maven.neoforged.net/releases/net/neoforged/neoforge/"+loader+"/neoforge-"+loader+"-installer.jar","neoforge_args",[]string{"--installServer"}},nil
 case "quilt":
  if !loaderRelease.MatchString(installer){return loaderBuildPlan{},errors.New("exact Quilt installer release required")}
  return loaderBuildPlan{"https://maven.quiltmc.org/repository/release/org/quiltmc/quilt-installer/"+installer+"/quilt-installer-"+installer+".jar","quilt_jar",[]string{"install","server",mc,loader,"--download-server","--install-dir=/server"}},nil
 }
 return loaderBuildPlan{},errors.New("unsupported installer family")
}

func writeBuiltBase(ctx context.Context,source,stem string,p installedPack)error{
 entry,e:=p.launchPath();if e!=nil{return e}
 file,st,e:=openWorldRegular(filepath.Join(source,entry),maxJar);if e!=nil{return errors.New("expected modern loader launch artifact not generated")}
 file.Close();if st.Size()==0{return errors.New("empty loader launch artifact")}
 out,e:=os.CreateTemp(filepath.Dir(stem),".base-");if e!=nil{return e};defer os.Remove(out.Name());defer out.Close()
 h:=sha256.New()
 z:=zip.NewWriter(io.MultiWriter(out,h))
 count:=0;remaining:=packExpandedLimit
 e=filepath.WalkDir(source,func(path string,d os.DirEntry,err error)error{
  if err!=nil{return err}
  if e:=ctx.Err();e!=nil{return e}
  if path==source{return nil}
  name,e:=filepath.Rel(source,path);if e!=nil{return e}
  if d.Type()&os.ModeSymlink!=0{return errors.New("loader generated symlink; refusing base")}
  if d.IsDir(){return nil}
  if !d.Type().IsRegular(){return errors.New("loader generated special file")}
  if !packBasePath(name){return nil} // Discard logs, scripts and unrelated output.
  count++;if count>worldEntries{return errors.New("too many loader files")}
  f,st,e:=openWorldRegular(path,maxJar);if e!=nil{return e};defer f.Close()
  if st.Size()>remaining{return errors.New("loader base expanded size limit exceeded")}
  w,e:=z.CreateHeader(&zip.FileHeader{Name:name,Method:zip.Deflate});if e!=nil{return e}
  n,e:=io.Copy(w,io.LimitReader(worldContextReader{ctx,f},st.Size()+1))
  if e!=nil{return e}
  if n!=st.Size(){return errors.New("loader file changed")}
  remaining-=n
  return nil
 })
 if e!=nil{return e}
 if e=z.Close();e!=nil{return e}
 if e=out.Sync();e!=nil{return e}
 st,e=out.Stat();if e!=nil{return e}
 if st.Size()>maxJar{return errors.New("loader archive exceeds 512 MiB")}
 if e=out.Close();e!=nil{return e}
 p.Base.SHA256=hex.EncodeToString(h.Sum(nil))
 data,e:=json.Marshal(p.Base);if e!=nil{return e}
 meta,e:=os.CreateTemp(filepath.Dir(stem),".profile-");if e!=nil{return e};defer os.Remove(meta.Name())
 if _,e=meta.Write(data);e==nil{e=meta.Sync()};ce:=meta.Close();if e!=nil{return e};if ce!=nil{return ce}
 if e=ctx.Err();e!=nil{return e}
 if e=os.Link(out.Name(),stem+".zip");e!=nil{return e}
 if e=os.Remove(out.Name());e!=nil{return e}
 if e=os.Link(meta.Name(),stem+".json");e!=nil{return e}
 if e=os.Remove(meta.Name());e!=nil{return e}
 return syncDirectory(filepath.Dir(stem))
}

func buildLoaderBase(ctx context.Context,root,family,mc,loader,installer,expected,image,engine string)error{
 plan,e:=makeLoaderPlan(family,mc,loader,installer);if e!=nil{return e}
 if !worldDigest.MatchString(expected)||!localImageID.MatchString(image){return errors.New("approved installer SHA-256 and image ID required")}
 if !filepath.IsAbs(root)||filepath.Clean(root)!=root||strings.ContainsAny(root,":,\n\r"){return errors.New("canonical mount-safe root required")}
 resolved,e:=filepath.EvalSymlinks(root);if e!=nil||resolved!=root{return errors.New("base root must not contain symlinks")}
 if e=privateBaseDir(root);e!=nil{return e}
 dir:=root
 for _,part:=range []string{family,mc}{
  dir=filepath.Join(dir,part)
  if e=os.Mkdir(dir,0700);e!=nil&&!os.IsExist(e){return e}
  if e=privateBaseDir(dir);e!=nil{return e}
 }
 stem:=filepath.Join(dir,loader)
 for _,p:=range []string{stem+".zip",stem+".json"}{if _,e=os.Lstat(p);!os.IsNotExist(e){return errors.New("loader base already exists; no overwrite")}}
 runtime,e:=checkContainerRuntime(engine,image,2);if e!=nil{return e};defer runtime.close()
 work,e:=os.MkdirTemp(root,".loader-build-");if e!=nil{return e}
 cleanup:=true
 defer func(){if cleanup{_ = os.RemoveAll(work)}else{fmt.Fprintln(os.Stderr,"Builder container may still exist; preserved",work)}}()
 stage:=filepath.Join(work,"server");if e=os.Mkdir(stage,0700);e!=nil{return e}
 installerPath:=filepath.Join(work,"installer.jar")
 f,e:=os.OpenFile(installerPath,os.O_CREATE|os.O_EXCL|os.O_WRONLY,0600);if e!=nil{return e}
 body,e:=fetchDownload(ctx,plan.url);if e!=nil{f.Close();return e}
 hash:=sha256.New()
 n,e:=io.Copy(io.MultiWriter(f,hash),io.LimitReader(worldContextReader{ctx,body},fabricLauncherLimit+1))
 body.Close()
 if e==nil{e=f.Sync()};ce:=f.Close();if e!=nil{return e};if ce!=nil{return ce}
 if n<1||n>fabricLauncherLimit||hex.EncodeToString(hash.Sum(nil))!=expected{return errors.New("loader installer digest or size mismatch")}
 var nonce [16]byte;if _,e=rand.Read(nonce[:]);e!=nil{return e}
 id:=hex.EncodeToString(nonce[:])
 r:=&containerRuntime{engineCLI:runtime,image:image,containerName:"omcp-loader-"+id,launchID:id}
 if e=r.requireAbsent();e!=nil{return e}
 args:=[]string{"run","--rm","--pull=never","--name",r.containerName,"--label","org.omcp.launch="+id}
 if engine=="podman"{args=append(args,"--userns=keep-id","--user",fmt.Sprintf("%d:%d",os.Getuid(),os.Getgid()),"--http-proxy=false")}else{args=append(args,"--user","0:0")}
 args=append(args,"--cap-drop=ALL","--security-opt=no-new-privileges","--read-only","--tmpfs","/tmp:rw,nosuid,nodev,size=256m","--pids-limit=256","--memory=3072m","--memory-swap=3200m","--cpus=2","--network=bridge","--volume",stage+":/server:rw,Z","--volume",installerPath+":/installer.jar:ro,Z","--workdir","/server","--env","HOME=/server","--entrypoint","java",image,"-Xmx2048M","-jar","/installer.jar")
 args=append(args,plan.args...)
 buildCtx,cancel:=context.WithTimeout(ctx,10*time.Minute)
 cmd:=runtime.cmd(buildCtx,args...);cmd.Stdout=os.Stdout;cmd.Stderr=os.Stderr
 runErr:=cmd.Run();cancel()
 if e=r.requireAbsent();e!=nil{
  if e=r.kill();e!=nil{cleanup=false;return errors.New("unable to confirm builder shutdown")}
  if e=r.requireAbsent();e!=nil{cleanup=false;return e}
 }
 if runErr!=nil{return fmt.Errorf("loader installer failed: %w",runErr)}
 p:=installedPack{Pack:packReport{Version:mc,Loader:family,LoaderVersion:loader},Base:packBase{Image:image,Launch:plan.launch}}
 return writeBuiltBase(ctx,stage,stem,p)
}
