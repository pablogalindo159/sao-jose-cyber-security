package main

import (
	"net"
	"os"
	"path/filepath"
	"strconv"
	"strings"
)

func contadoresRede() map[string]contagem {
	r := map[string]contagem{}
	is, _ := net.Interfaces()
	for _, i := range is {
		d := filepath.Join("/sys/class/net", i.Name)
		// Só placa física, ou a da máquina virtual, tem esta entrada.
		if _, err := os.Stat(filepath.Join(d, "device")); err != nil {
			continue
		}
		le := func(n string) (uint64, bool) {
			b, err := os.ReadFile(filepath.Join(d, "statistics", n))
			if err != nil {
				return 0, false
			}
			v, err := strconv.ParseUint(strings.TrimSpace(string(b)), 10, 64)
			return v, err == nil
		}
		rx, a := le("rx_bytes")
		tx, b := le("tx_bytes")
		if a && b {
			r[i.Name] = contagem{rx, tx}
		}
	}
	return r
}
