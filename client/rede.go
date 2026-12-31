package main

import (
	"net"
	"strings"
)

func redes() []Rede {
	r := []Rede{}
	is, _ := net.Interfaces()
	for _, i := range is {
		if i.Flags&net.FlagLoopback != 0 || i.Flags&net.FlagUp == 0 || strings.HasPrefix(i.Name, "veth") {
			continue
		}
		ips := []string{}
		as, _ := i.Addrs()
		for _, a := range as {
			if n, ok := a.(*net.IPNet); ok && !n.IP.IsLinkLocalUnicast() && len(ips) < 32 {
				ips = append(ips, n.IP.String())
			}
		}
		if len(ips) > 0 && len(r) < 64 {
			r = append(r, Rede{cortar(i.Name, 150), i.HardwareAddr.String(), ips})
		}
	}
	return r
}
