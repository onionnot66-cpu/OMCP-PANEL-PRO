package main

import "errors"

// Opt-in startup sync grants the enrolled panel authority only over bounded
// reservations. It does not add jobs or accept executable paths from the panel.
func fetchFleetManifest(c config,backend string,first,last int)([]fleetEntry,error){
 var response struct{Entries []fleetEntry `json:"entries"`}
 if err:=call(c,"manifest",c.Credential,map[string]any{"node_id":c.Node,"runtime":backend},&response);err!=nil{return nil,err}
 if response.Entries==nil||len(response.Entries)>32{return nil,errors.New("invalid fleet manifest response")}
 for _,entry:=range response.Entries{
  if entry.Port<first||entry.Port>last{return nil,errors.New("reservation port outside locally allowed range")}
 }
 return response.Entries,nil
}
