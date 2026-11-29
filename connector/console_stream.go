package main

import (
	"context"
	"crypto/rand"
	"encoding/base64"
	"encoding/hex"
	"time"
)

type liveGrant struct { generation string; cursor uint64 }
type consoleFrame struct {
	Instance string `json:"instance"`
	Grant string `json:"grant"`
	Stream string `json:"stream"`
	Start uint64 `json:"start"`
	End uint64 `json:"end"`
	Gap bool `json:"gap"`
	Data string `json:"data"`
}

func(b *consoleBuffer) delta(mark uint64)(uint64,uint64,[]byte){
	b.mu.Lock();defer b.mu.Unlock()
	first:=b.written-uint64(len(b.data))
	if mark>first{first=mark}
	if first>=b.written{return b.written,b.written,nil}
	return first,b.written,append([]byte(nil),b.data[first-(b.written-uint64(len(b.data))):]...)
}

// The heartbeat owns grant discovery. This goroutine owns delivery cursors and
// coalesces output independently of the job worker. Failed delivery is retried
// from the last acknowledged byte; slow consumers see an explicit gap.
func pushConsoleFrames(ctx context.Context,c config,f *fleet,updates <-chan map[string]liveGrant) {
	if f==nil || !f.allowLiveConsole || !f.allowOwnerControls{return}
	var nonce [16]byte;if _,err:=rand.Read(nonce[:]);err!=nil{return}
	stream:=hex.EncodeToString(nonce[:])
	tick:=time.NewTicker(time.Second);defer tick.Stop()
	cursors:=map[string]liveGrant{}
	for{
		select {
		case <-ctx.Done():return
		case grants:=<-updates:
			for id:=range cursors{if _,ok:=grants[id];!ok{delete(cursors,id)}}
			for id,g:=range grants{if old,ok:=cursors[id];!ok||old.generation!=g.generation{cursors[id]=g}}
		case <-tick.C:
			var frames []consoleFrame
			for id,g:=range cursors{
				server,_:=f.lookup(id);if server==nil{continue}
				first,end,data:=server.console.delta(g.cursor);if len(data)==0{continue}
				frames=append(frames,consoleFrame{id,g.generation,stream,first,end,first!=g.cursor,base64.StdEncoding.EncodeToString(data)})
			}
			if len(frames)==0{continue}
			var ack struct{OK bool}
			callCtx,cancel:=context.WithTimeout(ctx,4*time.Second)
			err:=callContext(callCtx,c,"console/frames",c.Credential,map[string]any{"node_id":c.Node,"frames":frames},&ack);cancel()
			if err==nil && ack.OK {for _,frame:=range frames{cursors[frame.Instance]=liveGrant{frame.Grant,frame.End}}}
		}
	}
}
