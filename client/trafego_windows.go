package main

import (
	"net"

	"golang.org/x/sys/windows"
)

func contadoresRede() map[string]contagem {
	r := map[string]contagem{}
	is, _ := net.Interfaces()
	for _, i := range is {
		l := windows.MibIfRow2{InterfaceIndex: uint32(i.Index)}
		if i.Flags&net.FlagLoopback != 0 || windows.GetIfEntry2Ex(0, &l) != nil {
			continue
		}
		// Bit 0: placa física. Bit 1: camada de filtro, que repete os números da placa.
		if l.InterfaceAndOperStatusFlags&3 == 1 {
			r[i.Name] = contagem{l.InOctets, l.OutOctets}
		}
	}
	return r
}
