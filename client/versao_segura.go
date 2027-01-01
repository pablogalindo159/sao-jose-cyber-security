package main

import (
	"context"
	"encoding/json"
	"errors"
	"os"
	"os/exec"
	"path/filepath"
	"strings"
	"time"
)

// Fica ao lado do programa e acompanha uma troca de versão até ela provar que funciona.
type marcaVersao struct {
	Para     string `json:"para,omitempty"`     // versão nova, ainda sem contato com o painel
	Inicios  int    `json:"inicios,omitempty"`  // quantas vezes ela já começou
	Recusada string `json:"recusada,omitempty"` // não funcionou aqui
}

const maxInicios = 4

func lerMarca(exe string) (m marcaVersao) {
	b, err := os.ReadFile(filepath.Join(filepath.Dir(exe), "versao.json"))
	if err == nil {
		_ = json.Unmarshal(b, &m)
	}
	return m
}

func (m marcaVersao) gravar(exe string) error {
	arq := filepath.Join(filepath.Dir(exe), "versao.json")
	if m == (marcaVersao{}) {
		if err := os.Remove(arq); err != nil && !errors.Is(err, os.ErrNotExist) {
			return err
		}
		return nil
	}
	b, _ := json.Marshal(m)
	if err := os.WriteFile(arq+".tmp", b, 0o600); err != nil {
		return err
	}
	return os.Rename(arq+".tmp", arq)
}

// Roda no início. Se a versão nova já caiu várias vezes sem falar com o painel, volta a anterior.
func conferirVersao(exe string) error {
	_ = os.Remove(exe + ".ruim")
	m := lerMarca(exe)
	if m.Para != versao {
		if m.Para != "" {
			m.Para, m.Inicios = "", 0
			_ = m.gravar(exe)
		}
		_ = os.Remove(exe + ".velho")
		return nil
	}
	m.Inicios++
	if m.Inicios > maxInicios {
		return voltarVersao(exe, "parou várias vezes")
	}
	return m.gravar(exe)
}

func voltarVersao(exe, motivo string) error {
	if _, err := os.Stat(exe + ".velho"); err != nil {
		registrar("Versão %s %s, e não há anterior guardada", versao, motivo)
		return marcaVersao{}.gravar(exe)
	}
	if err := os.Rename(exe, exe+".ruim"); err != nil {
		return err
	}
	if err := os.Rename(exe+".velho", exe); err != nil {
		_ = os.Rename(exe+".ruim", exe)
		return err
	}
	_ = marcaVersao{Recusada: versao}.gravar(exe)
	registrar("Versão %s %s: voltando à anterior", versao, motivo)
	return errReiniciar
}

// O painel aceitou os dados: a versão nova está aprovada nesta máquina.
func aprovarVersao(exe string) {
	if m := lerMarca(exe); m.Para == versao {
		_ = os.Remove(exe + ".velho")
		if m.Recusada == versao {
			m.Recusada = ""
		}
		m.Para, m.Inicios = "", 0
		_ = m.gravar(exe)
		registrar("Versão %s confirmada", versao)
	}
}

// Abre o programa baixado só para ele dizer a versão. Arquivo que não abre nunca entra no lugar do atual.
func abreCerto(arq, esperada string) error {
	ctx, fim := context.WithTimeout(context.Background(), 30*time.Second)
	defer fim()
	b, err := exec.CommandContext(ctx, arq, "versao").Output()
	if err != nil {
		return err
	}
	if !strings.HasSuffix(strings.TrimSpace(string(b)), " "+esperada) {
		return errors.New("respondeu outra versão")
	}
	return nil
}
