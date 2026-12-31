package main

import "errors"

func configurarAuditoria(p []string) error {
	if len(p) == 0 {
		return nil
	}
	return errors.New("o registro de quem mexe nos arquivos só funciona no Windows")
}

func consultarAuditoria(u uint64, _ bool) ([]registroWin, uint64, error) { return nil, u, nil }
