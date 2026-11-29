package main

import (
 "archive/zip"
 "bytes"
 "context"
 "os"
 "path/filepath"
 "testing"
)

func TestFullSnapshotRoundTrip(t *testing.T){
 source,stage:=t.TempDir(),t.TempDir()
 if err:=os.Mkdir(filepath.Join(source,"mods"),0700);err!=nil{t.Fatal(err)}
 if err:=os.WriteFile(filepath.Join(source,"mods","Example Mod.jar"),[]byte("test"),0600);err!=nil{t.Fatal(err)}
 var b bytes.Buffer
 if err:=writeFullZIP(context.Background(),source,&b);err!=nil{t.Fatal(err)}
 if err:=extractFullZIP(context.Background(),bytes.NewReader(b.Bytes()),int64(b.Len()),stage);err!=nil{t.Fatal(err)}
 data,err:=os.ReadFile(filepath.Join(stage,"mods","Example Mod.jar"))
 if err!=nil||string(data)!="test"{t.Fatalf("restore: %s %v",data,err)}
}
func TestFullSnapshotTraversal(t *testing.T){
 var b bytes.Buffer
 z:=zip.NewWriter(&b)
 w,err:=z.Create("../escape");if err!=nil{t.Fatal(err)}
 _,_=w.Write([]byte("unsafe"));if err=z.Close();err!=nil{t.Fatal(err)}
 if err=extractFullZIP(context.Background(),bytes.NewReader(b.Bytes()),int64(b.Len()),t.TempDir());err==nil{t.Fatal("accepted traversal")}
}
func TestFullSnapshotRejectsSymlink(t *testing.T){
 source:=t.TempDir()
 if err:=os.Symlink("/etc/passwd",filepath.Join(source,"bad"));err!=nil{t.Fatal(err)}
 if err:=writeFullZIP(context.Background(),source,&bytes.Buffer{});err==nil{t.Fatal("accepted symlink")}
}
