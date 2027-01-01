package main

import "errors"

func desviarSites(l []string, _ bool) error {
	if len(l) == 0 {
		return nil
	}
	return errors.New("o bloqueio em cada computador funciona só no Windows")
}

func dnsDoSistema() []string { return nil }
