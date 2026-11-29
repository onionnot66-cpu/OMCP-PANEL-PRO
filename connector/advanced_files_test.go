package main

import (
 "context"
 "os"
 "path/filepath"
 "testing"
)

func TestAdvancedPaths(t *testing.T){
 for _,path:=range []string{"../outside","/etc/passwd","plugins/../server.jar","plugins//a","server.properties","server.jar","omcp-software.json",".omcp-private","plugins/.omcp-x"}{if advancedPath(path){t.Errorf("accepted %q",path)}}
 for _,path:=range []string{"plugins/config.yml","mods/My Mod.jar","world/region/r.0.0.mca"}{if !advancedPath(path){t.Errorf("rejected %q",path)}}
}
func TestTreeDescriptorIsolation(t *testing.T){
 dir,out:=t.TempDir(),t.TempDir()
 if err:=os.WriteFile(filepath.Join(out,"private.txt"),[]byte("outside"),0600);err!=nil{t.Fatal(err)}
 if err:=os.Symlink(out,filepath.Join(dir,"escape"));err!=nil{t.Fatal(err)}
 root,err:=openGameRoot(dir);if err!=nil{t.Fatal(err)};defer root.Close()
 if p,_,err:=treeParent(root,"escape/private.txt");err==nil{p.Close();t.Fatal("followed symlink")}
 if err:=treeWrite(context.Background(),root,"new.txt",[]byte("hello"),"new");err!=nil{t.Fatal(err)}
 if err:=treeWrite(context.Background(),root,"new.txt",[]byte("changed"),"new");err==nil{t.Fatal("overwrote existing file")}
 if err:=treeWrite(context.Background(),root,"new.txt",[]byte("changed"),digestFile([]byte("hello")));err!=nil{t.Fatal(err)}
 if err:=treeWrite(context.Background(),root,"new.txt",[]byte("wrong"),digestFile([]byte("hello")));err==nil{t.Fatal("accepted stale hash")}
}
