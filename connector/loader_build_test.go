package main

import (
 "context"
 "os"
 "path/filepath"
 "strings"
 "testing"
)
func TestLoaderBuildPlans(t *testing.T){
 for _,tc:=range []struct{family,mc,loader,installer,url,launch string}{
  {"forge","1.20.1","47.4.0","","https://maven.minecraftforge.net/net/minecraftforge/forge/1.20.1-47.4.0/forge-1.20.1-47.4.0-installer.jar","forge_args"},
  {"neoforge","1.21.4","21.4.111","","https://maven.neoforged.net/releases/net/neoforged/neoforge/21.4.111/neoforge-21.4.111-installer.jar","neoforge_args"},
  {"quilt","1.21.4","0.28.1","0.12.1","https://maven.quiltmc.org/repository/release/org/quiltmc/quilt-installer/0.12.1/quilt-installer-0.12.1.jar","quilt_jar"},
 }{
  p,e:=makeLoaderPlan(tc.family,tc.mc,tc.loader,tc.installer)
  if e!=nil||p.url!=tc.url||p.launch!=tc.launch{t.Fatalf("invalid plan: %+v %v",p,e)}
 }
 if _,e:=makeLoaderPlan("neoforge","1.21.4","21.1.0","");e==nil{t.Fatal("mismatched NeoForge release")}
 if _,e:=makeLoaderPlan("forge","1.20.1","../other","");e==nil{t.Fatal("path escape accepted")}
}
func TestPackageBuiltLoaderBase(t *testing.T){
 root:=t.TempDir();source:=t.TempDir()
 p:=installedPack{Pack:packReport{Loader:"quilt",Version:"1.21.4",LoaderVersion:"0.28.1"},Base:packBase{Image:"sha256:"+strings.Repeat("a",64),Launch:"quilt_jar"}}
 if e:=os.WriteFile(filepath.Join(source,"quilt-server-launch.jar"),[]byte("launcher"),0600);e!=nil{t.Fatal(e)}
 if e:=os.WriteFile(filepath.Join(source,"run.sh"),[]byte("not packaged"),0600);e!=nil{t.Fatal(e)}
 if e:=os.MkdirAll(filepath.Join(root,"quilt","1.21.4"),0700);e!=nil{t.Fatal(e)}
 stem:=filepath.Join(root,"quilt","1.21.4","0.28.1")
 if e:=writeBuiltBase(context.Background(),source,stem,p);e!=nil{t.Fatal(e)}
 stage:=t.TempDir();remaining:=int64(1024)
 if _,e:=extractPackBase(context.Background(),root,stage,p.Pack,p.Base.Image,&remaining);e!=nil{t.Fatal(e)}
 if _,e:=os.Stat(filepath.Join(stage,"quilt-server-launch.jar"));e!=nil{t.Fatal(e)}
 if _,e:=os.Stat(filepath.Join(stage,"run.sh"));!os.IsNotExist(e){t.Fatal("unexpected script packaged")}
 if e:=os.Symlink("/etc/passwd",filepath.Join(source,"secret"));e!=nil{t.Fatal(e)}
 if e:=writeBuiltBase(context.Background(),source,stem+"-bad",p);e==nil{t.Fatal("symlink accepted")}
}
