package main

import "testing"

func TestProviderCommandArgs(t *testing.T){
 cases:=[]struct{p providerProfile; binary string; valid bool}{
  {providerProfile{Provider:"ngrok",Name:"minecraft",Config:"/private/ngrok.yml"},"ngrok",true},
  {providerProfile{Provider:"frp",Config:"/private/frpc.toml"},"frpc",true},
  {providerProfile{Provider:"rathole",Config:"/private/client.toml"},"rathole",true},
  {providerProfile{Provider:"playit",Config:"/private/playit.toml",Socket:"/private/playit.sock"},"playitd",true},
  {providerProfile{Provider:"ngrok",Name:"--all"},"",false},
  {providerProfile{Provider:"custom"},"",false},
  {providerProfile{Provider:"playit",Socket:"relative.sock"},"",false},
 }
 for _,c:=range cases{
  name,_,err:=c.p.commandArgs()
  if (err==nil)!=c.valid||name!=c.binary{t.Errorf("%s: %s %v",c.p.Provider,name,err)}
 }
}
