package main

import (
	"archive/zip"
	"context"
	"crypto/sha256"
	"crypto/sha512"
	"encoding/hex"
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"os"
	"path/filepath"
	"sort"
	"strings"
)

const packExpandedLimit int64 = 2 << 30
const packReceiptFile = "omcp-modpack.json"
const packIncomplete = ".omcp-pack-incomplete"

type packBase struct {
	SHA256 string `json:"sha256"`
	Image string `json:"java_image"`
	Launch string `json:"launch"`
}

type installedPack struct {
	Pack packReport `json:"pack"`
	Base packBase `json:"base"`
}

func (p installedPack) launchPath() (string, error) {
	v, l := p.Pack.Version, p.Pack.LoaderVersion
	if !releaseVersion.MatchString(v) || !loaderRelease.MatchString(l) || !localImageID.MatchString(p.Base.Image) {
		return "", errors.New("invalid installed loader receipt")
	}
	switch {
	case p.Base.Launch == "jar":
		return "server.jar", nil
	case p.Base.Launch == "quilt_jar" && p.Pack.Loader == "quilt":
		return "quilt-server-launch.jar", nil
	case p.Base.Launch == "forge_args" && p.Pack.Loader == "forge":
		return "libraries/net/minecraftforge/forge/"+v+"-"+l+"/unix_args.txt", nil
	case p.Base.Launch == "neoforge_args" && p.Pack.Loader == "neoforge":
		return "libraries/net/neoforged/neoforge/"+l+"/unix_args.txt", nil
	}
	return "", errors.New("unsupported loader launch method")
}

func packContentPath(name string) bool {
	if !validWorldPath(name) { return false }
	for _, part := range strings.Split(name, "/") { if strings.HasPrefix(part,".") { return false } }
	root, file, ok := strings.Cut(name, "/")
	if !ok || file=="" { return false }
	switch root {
	case "mods": return !strings.Contains(file,"/") && strings.HasSuffix(strings.ToLower(file),".jar")
	case "config","defaultconfigs": return true
	}
	return false
}

func packBasePath(name string) bool {
	return validWorldPath(name) && (name=="server.jar" || name=="fabric-server-launcher.properties" || name=="quilt-server-launch.jar" || name=="quilt-server-launcher.properties" ||
		name=="minecraft_server.jar" || strings.HasPrefix(name,"libraries/") || strings.HasPrefix(name,"versions/") ||
		strings.HasPrefix(name,".fabric/") || strings.HasPrefix(name,".quilt/"))
}

// All destinations are under a new, private, unmounted stage. Neither input
// archive can create symlinks, devices, hard links or files above that stage.
func packWrite(ctx context.Context, stage, name string, source io.Reader, size int64, expected string) error {
	if size < 0 || size > maxJar || !validWorldPath(name) { return errors.New("invalid pack file") }
	path:=filepath.Join(stage,filepath.FromSlash(name))
	if err:=os.MkdirAll(filepath.Dir(path),0700);err!=nil{return err}
	out,err:=os.OpenFile(path,os.O_CREATE|os.O_EXCL|os.O_WRONLY,0600);if err!=nil{return err}
	hash:=sha512.New()
	n,err:=io.Copy(io.MultiWriter(out,hash),io.LimitReader(worldContextReader{ctx,source},size+1))
	if err==nil && (n!=size || (expected!="" && hex.EncodeToString(hash.Sum(nil))!=expected)){err=errors.New("pack file integrity mismatch")}
	if err==nil {err=out.Sync()}
	closeErr:=out.Close();if err!=nil{return err};return closeErr
}

func expandPackEntry(ctx context.Context, stage,name string,z *zip.File, remaining *int64) error {
	if !z.Mode().IsRegular() || z.UncompressedSize64>uint64(*remaining) || z.UncompressedSize64>maxJar {return errors.New("pack extraction exceeds limits or contains special files")}
	size:=int64(z.UncompressedSize64)
	r,err:=z.Open();if err!=nil{return err};defer r.Close()
	if err:=packWrite(ctx,stage,name,r,size,"");err!=nil{return err}
	*remaining-=size
	return nil
}

func extractPackBase(ctx context.Context, root,stage string, report packReport, image string,remaining *int64)(installedPack,error){
	var p installedPack
	if !releaseVersion.MatchString(report.Version) || !hasString(modpackLoaders,report.Loader) || !loaderRelease.MatchString(report.LoaderVersion){return p,errors.New("invalid loader base selection")}
	stem:=filepath.Join(root, report.Loader, report.Version, report.LoaderVersion)
	b,err:=readPrivateFile(stem+".json",4096);if err!=nil{return p,errors.New("approved base profile missing for exact loader and Minecraft release")}
	p.Pack=report
	if json.Unmarshal(b,&p.Base)!=nil || !worldDigest.MatchString(p.Base.SHA256) || p.Base.Image!=image {return p,errors.New("invalid profile or incompatible fleet Java image")}
	entry,err:=p.launchPath();if err!=nil{return p,err}
	file,stat,err:=openWorldRegular(stem+".zip",maxJar);if err!=nil{return p,err};defer file.Close()
	h:=sha256.New()
	if _,err:=io.Copy(h,worldContextReader{ctx,file});err!=nil{return p,err}
	if hex.EncodeToString(h.Sum(nil))!=p.Base.SHA256{return p,errors.New("loader base SHA-256 mismatch")}
	z,err:=zip.NewReader(file,stat.Size());if err!=nil{return p,err}
	if len(z.File)>worldEntries{return p,errors.New("loader base entry limit exceeded")}
	for _,member:=range z.File{
		if member.FileInfo().IsDir(){continue}
		if !packBasePath(member.Name){return p,fmt.Errorf("unsupported loader base file %q", member.Name)}
		if err:=expandPackEntry(ctx,stage,member.Name,member,remaining);err!=nil{return p,err}
	}
	if st,err:=os.Stat(filepath.Join(stage,entry));err!=nil || !st.Mode().IsRegular() || st.Size()==0 {return p,errors.New("loader entry point missing")}
	return p,nil
}

func materializePack(ctx context.Context,z *zip.Reader,stage string,remaining *int64)error{
	var idx packIndex
	overrides:=map[string]*zip.File{}
	for _,prefix:=range []string{"overrides/","server-overrides/"}{
		for _,member:=range z.File{
			if member.FileInfo().IsDir(){continue}
			if member.Name=="modrinth.index.json" && prefix=="overrides/"{
				r,err:=member.Open();if err!=nil{return err}
				err=json.NewDecoder(io.LimitReader(r,2<<20)).Decode(&idx);r.Close();if err!=nil{return err}
			}
			if !strings.HasPrefix(member.Name,prefix){continue}
			name:=strings.TrimPrefix(member.Name,prefix)
			if !packContentPath(name){return fmt.Errorf("unsupported server override %q",name)}
			overrides[name]=member
		}
	}
	for _,file:=range idx.Files{
		if file.Env["server"]=="unsupported" || file.Env["server"]=="optional" {
			// An explicit server override may replace a common file, but never
			// install a file explicitly declared to be client-only.
			if file.Env["server"]=="unsupported"{delete(overrides,file.Path)}
			continue
		}
		if !packContentPath(file.Path){return fmt.Errorf("unsupported server file %q",file.Path)}
		if _,replaced:=overrides[file.Path];replaced{continue}
		if file.FileSize>*remaining{return errors.New("server pack exceeds configured install limit")}
		var origin string
		for _,candidate:=range file.Downloads{if pluginURL(candidate,"cdn.modrinth.com"){origin=candidate;break}}
		if origin==""{return fmt.Errorf("no approved download for %q",file.Path)}
		body,err:=pluginGet(ctx,origin,"cdn.modrinth.com");if err!=nil{return err}
		err=packWrite(ctx,stage,file.Path,body,file.FileSize,file.Hashes["sha512"]);body.Close()
		if err!=nil{return err};*remaining-=file.FileSize
	}
	names:=make([]string,0,len(overrides));for name:=range overrides{names=append(names,name)};sort.Strings(names)
	for _,name:=range names{if err:=expandPackEntry(ctx,stage,name,overrides[name],remaining);err!=nil{return err}}
	return nil
}

func(f *fleet) installModpack(ctx context.Context,s *supervisor,j job)(bool,string){
	p:=j.Payload
	r,ok:=s.backend.(*containerRuntime)
	if !ok || !f.allowModpacks || f.packBases=="" || !p.AcceptEULA || !hasString(modpackLoaders,p.ModpackLoader) || !pluginHash.MatchString(p.PluginSHA512){return false,"isolated loader base, selected archive and explicit EULA acceptance required"}
	if s.running(){return false,"stop the instance before installation"}
	if err:=r.requireAbsent();err!=nil{return false,err.Error()}
	if _,err:=os.Lstat(s.dir);!os.IsNotExist(err){return false,"fresh reservation directory required; existing data preserved"}
	archive:=filepath.Join(f.root,".omcp-staged-pack-"+p.InstanceID+".mrpack")
	file,stat,err:=openWorldRegular(archive,modpackLimit);if err!=nil{return false,err.Error()};defer file.Close()
	h:=sha512.New();if _,err:=io.Copy(h,worldContextReader{ctx,file});err!=nil{return false,err.Error()}
	if hex.EncodeToString(h.Sum(nil))!=p.PluginSHA512{return false,"staged package no longer matches reviewed release"}
	z,err:=zip.NewReader(file,stat.Size());if err!=nil{return false,err.Error()}
	report,err:=inspectPackReader(z,p.Version,p.ModpackLoader,p.PluginSHA512);if err!=nil{return false,err.Error()}
	stage,err:=os.MkdirTemp(f.root,".omcp-pack-build-");if err!=nil{return false,err.Error()};defer os.RemoveAll(stage)
	remaining:=packExpandedLimit
	if p.DiskMiB<1{return false,"missing instance disk budget"}
	if p.DiskMiB<remaining/(1<<20){remaining=p.DiskMiB*(1<<20)}
	receipt,err:=extractPackBase(ctx,f.packBases,stage,report,r.image,&remaining);if err!=nil{return false,err.Error()}
	if err:=materializePack(ctx,z,stage,&remaining);err!=nil{return false,err.Error()}
	receipt.Pack.State="installed"
	meta,err:=json.Marshal(receipt);if err!=nil{return false,err.Error()}
	for name,content:=range map[string]string{packReceiptFile:string(meta),"eula.txt":"eula=true\n","server.properties":fmt.Sprintf("server-port=%d\nserver-ip=\nonline-mode=true\nenable-rcon=false\n",p.Port)}{
		if err:=packWrite(ctx,stage,name,strings.NewReader(content),int64(len(content)),"");err!=nil{return false,err.Error()}
	}
	// Mkdir gives exclusive ownership without ever replacing a concurrent
	// destination. An interruption during publication leaves a startup guard.
	if err:=ctx.Err();err!=nil{return false,err.Error()}
	entries,err:=os.ReadDir(stage);if err!=nil{return false,err.Error()}
	if err:=os.Mkdir(s.dir,0700);err!=nil{return false,err.Error()}
	guard:=filepath.Join(s.dir,packIncomplete)
	if err:=os.WriteFile(guard,[]byte(j.ID),0600);err!=nil{return false,err.Error()}
	if err:=syncDirectory(s.dir);err!=nil{return false,err.Error()}
	for _,entry:=range entries{if err:=os.Rename(filepath.Join(stage,entry.Name()),filepath.Join(s.dir,entry.Name()));err!=nil{return false,err.Error()}}
	if err:=syncDirectory(s.dir);err!=nil{return false,err.Error()}
	if err:=os.Remove(guard);err!=nil{return false,err.Error()}
	if err:=syncDirectory(s.dir);err!=nil{return false,err.Error()}
	if err:=syncDirectory(f.root);err!=nil{return false,err.Error()}
	return true,string(meta)
}
