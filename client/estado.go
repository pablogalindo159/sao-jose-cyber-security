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
	Acesso  string    `json:"acesso,omitempty"` // ID do acesso remoto; a senha nunca passa por aqui
}

func caminhoEstado() string {
	e, err := os.Executable()
	if err != nil {
		return "estado.json"
	}
	return filepath.Join(filepath.Dir(e), "estado.json")
}

func gravarEstado(cliente, acesso string) {
	if plataforma != "windows" {
		return
	}
	b, _ := json.Marshal(EstadoPublico{cliente, time.Now(), versao, acesso})
	_ = os.WriteFile(caminhoEstado(), b, 0o644)
}
