package main

import (
	"encoding/json"
	"errors"
	"os"
	"path/filepath"
	"time"
)

type Config struct {
	Servidor  string    `json:"servidor"`
	UUID      string    `json:"uuid"`
	Token     string    `json:"token"`
	Cliente   string    `json:"cliente"`
	AtivadoEm time.Time `json:"ativado_em"`
}

func caminhoConfig() string { return filepath.Join(pastaDados(), "config.json") }

func lerConfig() (*Config, error) {
	b, err := os.ReadFile(caminhoConfig())
	if errors.Is(err, os.ErrNotExist) {
		return nil, errors.New("este computador ainda não foi ativado")
	}
	if err != nil {
		return nil, err
	}
	var c Config
	if err := json.Unmarshal(b, &c); err != nil {
		return nil, err
	}
	if c.Token == "" || c.Servidor == "" {
		return nil, errors.New("configuração incompleta; ative novamente")
	}
	return &c, nil
}

func gravarConfig(c *Config) error {
	if err := prepararPasta(pastaDados()); err != nil {
		return err
	}
	b, err := json.MarshalIndent(c, "", "  ")
	if err != nil {
		return err
	}
	tmp := caminhoConfig() + ".tmp"
	if err := os.WriteFile(tmp, b, 0o600); err != nil {
		return err
	}
	return os.Rename(tmp, caminhoConfig())
}
