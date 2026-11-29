package main

import (
 "context"
 "crypto/sha256"
 "encoding/hex"
 "encoding/json"
 "errors"
 "fmt"
 "io"
 "net/http"
 "os"
 "path/filepath"
)

const binaryFileLimit int64=32*1024*1024

// Publish only a verified nonempty new file. The parent descriptor was opened
// through no-follow traversal and remains pinned throughout the transfer.
func publishTreeUpload(ctx context.Context,parent *os.File,name string,body io.Reader,size int64,digest string)error{
 if size<1||size>binaryFileLimit||!worldDigest.MatchString(digest)||!advancedPath(name)||filepath.Base(name)!=name{return errors.New("invalid file transfer metadata")}
 if _,e:=treeStat(parent,name);!os.IsNotExist(e){return errors.New("destination already exists or is unsafe")}
 base:=fmt.Sprintf("/proc/self/fd/%d",parent.Fd())
 tmp,e:=os.CreateTemp(base,".omcp-transfer-");if e!=nil{return e}
 defer os.Remove(tmp.Name());defer tmp.Close()
 h:=sha256.New()
 n,e:=io.Copy(io.MultiWriter(tmp,h),io.LimitReader(worldContextReader{ctx,body},size+1))
 if e!=nil{return e}
 if n!=size||hex.EncodeToString(h.Sum(nil))!=digest{return errors.New("binary size or checksum mismatch")}
 if e=tmp.Sync();e!=nil{return e};if e=tmp.Close();e!=nil{return e}
 if e=ctx.Err();e!=nil{return e}
 if e=os.Link(tmp.Name(),filepath.Join(base,name));e!=nil{return e}
 if e=os.Remove(tmp.Name());e!=nil{return e}
 return parent.Sync()
}
func(f *fleet) binaryFileJob(ctx context.Context,s *supervisor,j job)(bool,string){
 if !f.allowAdvancedFiles||(f.backend!="docker"&&f.backend!="podman"){return false,"isolated advanced file manager opt-in required"}
 if s.running(){return false,"stop server before binary transfers"}
 if e:=s.backend.requireAbsent();e!=nil{return false,e.Error()}
 root,e:=openGameRoot(s.dir);if e!=nil{return false,e.Error()};defer root.Close()
 p:=j.Payload
 parent,name,e:=treeParent(root,p.File);if e!=nil{return false,e.Error()};defer parent.Close()
 switch j.Action{
 case "instance.file_tree_import":
  if p.TransferBytes<1||p.TransferBytes>binaryFileLimit||!worldDigest.MatchString(p.TransferSHA256){return false,"invalid file upload metadata"}
  if _,e=treeStat(parent,name);!os.IsNotExist(e){return false,"destination already exists or is unsafe"}
  resp,e:=transferRequest(ctx,f.transferConfig,j,http.MethodGet,nil,0,"");if e!=nil{return false,e.Error()};defer resp.Body.Close()
  if resp.ContentLength!=p.TransferBytes||resp.Header.Get("X-OMCP-SHA256")!=p.TransferSHA256{return false,"upload response metadata mismatch"}
  if e=publishTreeUpload(ctx,parent,name,resp.Body,p.TransferBytes,p.TransferSHA256);e!=nil{return false,e.Error()}
  return true,"verified new server file uploaded"
 case "instance.file_tree_export":
  if !worldDigest.MatchString(p.Expected){return false,"inspect exact file before download"}
  file,st,e:=treeRegular(parent,name,binaryFileLimit);if e!=nil{return false,e.Error()};defer file.Close()
  if st.Size<1{return false,"empty file export not supported"}
  h:=sha256.New()
  n,e:=io.Copy(h,io.LimitReader(worldContextReader{ctx,file},st.Size+1))
  if e!=nil||n!=st.Size||hex.EncodeToString(h.Sum(nil))!=p.Expected{return false,"file changed; inspect again"}
  resp,e:=transferRequest(ctx,f.transferConfig,j,http.MethodPost,io.NewSectionReader(file,0,st.Size),st.Size,p.Expected)
  if e!=nil{return false,e.Error()};defer resp.Body.Close()
  var ack struct{OK bool}
  if e=json.NewDecoder(io.LimitReader(resp.Body,4096)).Decode(&ack);e!=nil||!ack.OK{return false,"export acknowledgement failed"}
  return true,"verified file available in private panel spool"
 default:return false,"unsupported binary operation"
 }
}
