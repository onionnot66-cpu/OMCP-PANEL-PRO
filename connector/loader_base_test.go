package main

import (
 "archive/zip"
 "bytes"
 "context"
 "crypto/sha256"
 "encoding/hex"
 "io"
 "net/http"
 "os"
 "path/filepath"
 "strings"
 "testing"
)

func TestFabricBaseProvisioning(t *testing.T){
 root:=t.TempDir()
 if e:=os.Chmod(root,0700);e!=nil{t.Fatal(e)}
 var jar bytes.Buffer
 z:=zip.NewWriter(&jar)
 w,e:=z.Create("META-INF/MANIFEST.MF");if e!=nil{t.Fatal(e)}
 if _,e=w.Write([]byte("Manifest-Version: 1.0\n"));e!=nil{t.Fatal(e)}
 if e=z.Close();e!=nil{t.Fatal(e)}
 digest:=sha256.Sum256(jar.Bytes());expected:=hex.EncodeToString(digest[:])
 old:=downloadClient;defer func(){downloadClient=old}()
 downloadClient=&http.Client{Transport:pluginFixtureTransport(func(r *http.Request)(*http.Response,error){
  if r.URL.String()!="https://meta.fabricmc.net/v2/versions/loader/1.21.4/0.16.10/1.0.1/server/jar"{t.Fatalf("unexpected URL %s",r.URL)}
  return &http.Response{StatusCode:200,Header:make(http.Header),Body:io.NopCloser(bytes.NewReader(jar.Bytes()))},nil
 })}
 image:="sha256:"+strings.Repeat("a",64)
 ctx:=context.Background()
 if e=fabricBase(ctx,root,"1.21.4","0.16.10","1.0.1",strings.Repeat("b",64),image);e==nil{t.Fatal("invalid digest accepted")}
 if e=fabricBase(ctx,root,"1.21.4","0.16.10","1.0.1",expected,image);e!=nil{t.Fatal(e)}
 stage:=t.TempDir();remaining:=int64(1<<20)
 if _,e=extractPackBase(ctx,root,stage,packReport{Version:"1.21.4",Loader:"fabric",LoaderVersion:"0.16.10"},image,&remaining);e!=nil{t.Fatal(e)}
 if b,e:=os.ReadFile(filepath.Join(stage,"server.jar"));e!=nil||!bytes.Equal(b,jar.Bytes()){t.Fatal("launcher differs")}
 if e=fabricBase(ctx,root,"1.21.4","0.16.10","1.0.1",expected,image);e==nil{t.Fatal("existing profile overwritten")}
}
