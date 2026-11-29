package main

import (
 "bytes"
 "context"
 "os"
 "path/filepath"
 "testing"
)

func TestBinaryPublish(t *testing.T){
 dir:=t.TempDir()
 root,e:=openGameRoot(dir);if e!=nil{t.Fatal(e)};defer root.Close()
 body:=[]byte{0,1,255,128,32}
 ctx:=context.Background()
 if e=publishTreeUpload(ctx,root,"payload.jar",bytes.NewReader(body),int64(len(body)),digestFile([]byte("wrong")));e==nil{t.Fatal("accepted wrong digest")}
 if _,e=os.Stat(filepath.Join(dir,"payload.jar"));!os.IsNotExist(e){t.Fatal("corrupt file published")}
 if e=publishTreeUpload(ctx,root,"payload.jar",bytes.NewReader(body),int64(len(body)),digestFile(body));e!=nil{t.Fatal(e)}
 actual,e:=os.ReadFile(filepath.Join(dir,"payload.jar"));if e!=nil||!bytes.Equal(actual,body){t.Fatal("binary content mismatch")}
 if e=publishTreeUpload(ctx,root,"payload.jar",bytes.NewReader(body),int64(len(body)),digestFile(body));e==nil{t.Fatal("overwrote existing file")}
}
