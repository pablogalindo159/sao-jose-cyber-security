package main

import (
	"encoding/json"
	"os"
	"path/filepath"
	"time"
)

// Situação sem segredos, lida pelo ícone da bandeja.
type EstadoPublico struct {
	Cliente string    `json:"cliente"`
	Contato time.Time `json:"contato"`
	Versao  string    `json:"versao"`
}

func caminhoEstado() string {
	e, err := os.Executable()
	if err != nil {
		return "estado.json"
	}
	return filepath.Join(filepath.Dir(e), "estado.json")
}

func gravarEstado(cliente string) {
	if plataforma != "windows" {
		return
	}
	b, _ := json.Marshal(EstadoPublico{cliente, time.Now(), versao})
	_ = os.WriteFile(caminhoEstado(), b, 0o644)
}
