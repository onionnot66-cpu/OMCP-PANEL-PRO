package main

import (
 "context"
 "crypto/sha256"
 "encoding/base64"
 "encoding/hex"
 "encoding/json"
 "errors"
 "fmt"
 "io"
 "os"
 "sort"
 "strings"
 "syscall"
 "unicode/utf8"
)

const treeHashLimit int64=256*1024*1024
const treeOpenPath=0x200000 // Linux O_PATH: inspect without opening device/FIFO data.

func advancedPath(path string)bool{
 if !validFullPath(path){return false}
 parts:=strings.Split(path,"/")
 for _,part:=range parts{if strings.HasPrefix(strings.ToLower(part),".omcp-"){return false}}
 first:=strings.ToLower(parts[0])
 if strings.HasPrefix(first,"omcp-"){return false}
 switch first{case "server.jar","server.properties","eula.txt":return false}
 return true
}
func treeDir(root *os.File,path string)(*os.File,error){
 if path!=""&&!advancedPath(path){return nil,errors.New("unsafe or protected server path")}
 fd,e:=syscall.Openat(int(root.Fd()),".",syscall.O_RDONLY|syscall.O_DIRECTORY|syscall.O_NOFOLLOW|syscall.O_CLOEXEC,0);if e!=nil{return nil,e}
 if path!=""{
  for _,part:=range strings.Split(path,"/"){
   next,e:=syscall.Openat(fd,part,syscall.O_RDONLY|syscall.O_DIRECTORY|syscall.O_NOFOLLOW|syscall.O_CLOEXEC,0)
   syscall.Close(fd)
   if e!=nil{return nil,e};fd=next
  }
 }
 return os.NewFile(uintptr(fd),fmt.Sprintf("/proc/self/fd/%d",fd)),nil
}
func treeParent(root *os.File,path string)(*os.File,string,error){
 if !advancedPath(path){return nil,"",errors.New("unsafe or protected server path")}
 i:=strings.LastIndexByte(path,'/')
 dir,name:="",path
 if i>=0{dir,name=path[:i],path[i+1:]}
 f,e:=treeDir(root,dir);return f,name,e
}
func treeStat(parent *os.File,name string)(syscall.Stat_t,error){
 var st syscall.Stat_t
 fd,e:=syscall.Openat(int(parent.Fd()),name,treeOpenPath|syscall.O_NOFOLLOW|syscall.O_CLOEXEC,0)
 if e!=nil{return st,e};defer syscall.Close(fd)
 e=syscall.Fstat(fd,&st);if e!=nil{return st,e}
 if st.Uid!=uint32(os.Geteuid()){return st,errors.New("file not owned by connector")}
 switch st.Mode&syscall.S_IFMT{
 case syscall.S_IFDIR:return st,nil
 case syscall.S_IFREG:if st.Nlink==1{return st,nil}
 }
 return st,errors.New("links and special files are not accessible")
}
func treeRegular(parent *os.File,name string,limit int64)(*os.File,syscall.Stat_t,error){
 st,e:=treeStat(parent,name)
 if e!=nil{return nil,st,e}
 if st.Mode&syscall.S_IFMT!=syscall.S_IFREG||st.Size<0||st.Size>limit{return nil,st,errors.New("regular file exceeds operation limit")}
 fd,e:=syscall.Openat(int(parent.Fd()),name,syscall.O_RDONLY|syscall.O_NOFOLLOW|syscall.O_NONBLOCK|syscall.O_CLOEXEC,0)
 if e!=nil{return nil,st,e}
 var actual syscall.Stat_t
 if e=syscall.Fstat(fd,&actual);e!=nil||actual.Ino!=st.Ino||actual.Dev!=st.Dev||actual.Nlink!=1||actual.Size!=st.Size||actual.Uid!=st.Uid||actual.Mode!=st.Mode{syscall.Close(fd);return nil,st,errors.New("file changed during inspection")}
 return os.NewFile(uintptr(fd),name),actual,nil
}
func treeDigest(ctx context.Context,parent *os.File,name string)(string,error){
 st,e:=treeStat(parent,name);if e!=nil{return "",e}
 if st.Mode&syscall.S_IFMT==syscall.S_IFDIR{return "directory",nil}
 f,st,e:=treeRegular(parent,name,treeHashLimit);if e!=nil{return "",e};defer f.Close()
 h:=sha256.New()
 n,e:=io.Copy(h,io.LimitReader(worldContextReader{ctx,f},st.Size+1));if e!=nil{return "",e}
 if n!=st.Size{return "",errors.New("file changed during inspection")}
 return hex.EncodeToString(h.Sum(nil)),nil
}
type treeEntry struct{Name string `json:"name"`;Kind string `json:"kind"`;Bytes int64 `json:"bytes"`}
type treePage struct{Entries []treeEntry `json:"entries"`;Next int `json:"next_offset"`}
func listTree(root *os.File,path string,offset int)(treePage,error){
 result:=treePage{Entries:[]treeEntry{},Next:-1}
 if offset<0||offset>8192{return result,errors.New("invalid directory offset")}
 dir,e:=treeDir(root,path);if e!=nil{return result,e};defer dir.Close()
 names,e:=dir.Readdirnames(8193);if e!=nil&&e!=io.EOF{return result,e}
 if len(names)>8192{return result,errors.New("directory exceeds 8192 entries")}
 sort.Strings(names)
 if offset>len(names){return result,errors.New("directory changed; refresh")}
 for i:=offset;i<len(names);i++{
  name:=names[i];rel:=name;if path!=""{rel=path+"/"+name}
  if !advancedPath(rel){continue}
  st,e:=treeStat(dir,name)
  item:=treeEntry{Name:name,Kind:"blocked"}
  if e==nil{
   if st.Mode&syscall.S_IFMT==syscall.S_IFDIR{item.Kind="directory"}else{item.Kind="file";item.Bytes=st.Size}
  }
  result.Entries=append(result.Entries,item)
  b,_:=json.Marshal(result)
  if len(b)>3800||len(result.Entries)>20{result.Entries=result.Entries[:len(result.Entries)-1];result.Next=i;break}
 }
 return result,nil
}
func treeWrite(ctx context.Context,parent *os.File,name string,b []byte,expected string)error{
 if len(b)>fileLimit||!utf8.Valid(b){return errors.New("only small UTF-8 files supported")}
 if e:=ctx.Err();e!=nil{return e}
 if expected=="new"{
  fd,e:=syscall.Openat(int(parent.Fd()),name,syscall.O_WRONLY|syscall.O_CREAT|syscall.O_EXCL|syscall.O_NOFOLLOW|syscall.O_CLOEXEC,0600)
  if e!=nil{return e}
  f:=os.NewFile(uintptr(fd),name);_,e=f.Write(b);if e==nil{e=f.Sync()};ce:=f.Close()
  if e!=nil||ce!=nil{_ = syscall.Unlinkat(int(parent.Fd()),name);return errors.New("file creation failed")}
  return parent.Sync()
 }
 f,st,e:=treeRegular(parent,name,fileLimit);if e!=nil{return e}
 old,e:=io.ReadAll(io.LimitReader(f,fileLimit+1));f.Close()
 if e!=nil||int64(len(old))!=st.Size||!utf8.Valid(old)||digestFile(old)!=expected{return errors.New("text changed; read it again")}
 if e=ctx.Err();e!=nil{return e}
 if e=replaceGameFile(parent,name,b);e!=nil{return e}
 return parent.Sync()
}
func(f *fleet) advancedFileJob(ctx context.Context,s *supervisor,j job)(bool,string){
 if !f.allowAdvancedFiles||(f.backend!="docker"&&f.backend!="podman"){return false,"local isolated advanced file manager opt-in required"}
 if s.running(){return false,"stop server before file operations"}
 if e:=s.backend.requireAbsent();e!=nil{return false,e.Error()}
 root,e:=openGameRoot(s.dir);if e!=nil{return false,e.Error()};defer root.Close()
 p:=j.Payload
 var result any
 if j.Action=="instance.file_tree_list"{result,e=listTree(root,p.File,p.Offset)}else{
  parent,name,err:=treeParent(root,p.File);if err!=nil{return false,err.Error()};defer parent.Close()
  switch j.Action{
  case "instance.file_tree_stat":
   var digest string;digest,e=treeDigest(ctx,parent,name)
   result=map[string]string{"file":p.File,"sha256":digest}
  case "instance.file_tree_read":
   file,st,err:=treeRegular(parent,name,fileLimit);if err!=nil{return false,err.Error()}
   b,err:=io.ReadAll(io.LimitReader(file,fileLimit+1));file.Close()
   if err!=nil||int64(len(b))!=st.Size||!utf8.Valid(b){return false,"not a stable UTF-8 text file"}
   result=map[string]string{"file":p.File,"sha256":digestFile(b),"content_base64":base64.StdEncoding.EncodeToString(b)}
  case "instance.file_tree_write":
   b,err:=base64.StdEncoding.DecodeString(p.Content);if err!=nil{return false,"invalid file encoding"}
   e=treeWrite(ctx,parent,name,b,p.Expected);result=map[string]string{"saved":p.File,"sha256":digestFile(b)}
  case "instance.file_tree_mkdir":
   if err=ctx.Err();err!=nil{return false,err.Error()}
   e=syscall.Mkdirat(int(parent.Fd()),name,0700);if e==nil{e=parent.Sync()}
   result=map[string]string{"created":p.File}
  case "instance.file_tree_delete","instance.file_tree_rename":
   digest,err:=treeDigest(ctx,parent,name);if err!=nil{return false,err.Error()}
   if digest!=p.Expected{return false,"path changed; inspect again"}
   if err=ctx.Err();err!=nil{return false,err.Error()}
   if j.Action=="instance.file_tree_delete"{
    if digest=="directory"{e=syscall.Rmdir(fmt.Sprintf("/proc/self/fd/%d/%s",parent.Fd(),name))}else{e=syscall.Unlinkat(int(parent.Fd()),name)}
    if e==nil{e=parent.Sync()}
    result=map[string]string{"deleted":p.File}
   }else{
    dest,to,err:=treeParent(root,p.Destination);if err!=nil{return false,err.Error()};defer dest.Close()
    if _,err=treeStat(dest,to);!os.IsNotExist(err){return false,"destination already exists or is unsafe"}
    // All actions run under the stopped server mutex. No concurrent operator
    // writes are supported. Rename never intentionally overwrites a path.
    e=syscall.Renameat(int(parent.Fd()),name,int(dest.Fd()),to)
    if e==nil{e=parent.Sync()};if e==nil{e=dest.Sync()}
    result=map[string]string{"moved":p.File,"destination":p.Destination}
   }
  default:return false,"unknown file tree action"
  }
 }
 if e!=nil{return false,e.Error()}
 b,e:=json.Marshal(result);if e!=nil||len(b)>4096{return false,"file result exceeds limit"}
 return true,string(b)
}
