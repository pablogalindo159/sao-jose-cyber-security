package main

import (
	"crypto/sha256"
	"encoding/hex"
	"errors"
	"fmt"
	"io"
	"net/http"
	"os"
	"path/filepath"
	"regexp"
	"slices"
	"strings"
	"sync"
	"time"
)

// Cópia do backup do painel, guardada fora da VPS. Chega cifrada; esta máquina não tem a senha.
type RefCopia struct {
	Arquivo string `json:"arquivo"`
	SHA256  string `json:"sha256"`
}

type EstadoCopia struct {
	Arquivo string `json:"arquivo,omitempty"`
	Pasta   string `json:"pasta"`
	Erro    string `json:"erro,omitempty"`
}

const copiasGuardadas = 14

var reCopia = regexp.MustCompile(`^sjcyber-\d{8}-\d{4}\.tar\.gpg$`)

type guardaCopia struct {
	mu      sync.Mutex
	rodando bool
	tentou  time.Time
	estado  *EstadoCopia
}

var pastaCopias = func() string { return filepath.Join(pastaDados(), "copias") }

func (g *guardaCopia) situacao() *EstadoCopia {
	g.mu.Lock()
	defer g.mu.Unlock()
	return g.estado
}

func (g *guardaCopia) ajustar(c *Config, ref *RefCopia) {
	g.mu.Lock()
	defer g.mu.Unlock()
	if ref == nil {
		g.estado = nil
		return
	}
	// Com erro, tenta de novo a cada 30 minutos.
	if g.rodando || g.estado != nil && (g.estado.Arquivo == ref.Arquivo && g.estado.Erro == "" || g.estado.Erro != "" && time.Since(g.tentou) < 30*time.Minute) {
		return
	}
	g.rodando, g.tentou = true, time.Now()
	go func() {
		e := EstadoCopia{Arquivo: ref.Arquivo, Pasta: pastaCopias()}
		if err := baixarCopia(c, *ref, e.Pasta); err != nil {
			e.Arquivo, e.Erro = "", cortar(err.Error(), 240)
			registrar("Cópia do painel: %v", err)
		}
		g.mu.Lock()
		defer g.mu.Unlock()
		g.rodando, g.estado = false, &e
	}()
}

func baixarCopia(c *Config, ref RefCopia, pasta string) error {
	if !reCopia.MatchString(ref.Arquivo) {
		return errors.New("nome de arquivo inválido")
	}
	if err := prepararPasta(pasta); err != nil {
		return err
	}
	arq := filepath.Join(pasta, ref.Arquivo)
	if soma, err := somaArquivo(arq); err == nil && strings.EqualFold(soma, ref.SHA256) {
		return nil
	}
	req, err := http.NewRequest("GET", c.Servidor+"/api/v1/copia/"+ref.Arquivo, nil)
	if err != nil {
		return err
	}
	req.Header.Set("Authorization", "Bearer "+c.Token)
	req.Header.Set("User-Agent", "SJCyber/"+versao)
	cl := *clienteHTTP
	cl.Timeout = 2 * time.Hour
	r, err := cl.Do(req)
	if err != nil {
		return err
	}
	defer r.Body.Close()
	if r.StatusCode != 200 {
		return fmt.Errorf("resposta %d do painel", r.StatusCode)
	}
	f, err := os.OpenFile(arq+".tmp", os.O_CREATE|os.O_TRUNC|os.O_WRONLY, 0o600)
	if err != nil {
		return err
	}
	h := sha256.New()
	_, err = io.Copy(io.MultiWriter(f, h), r.Body)
	if e := f.Close(); err == nil {
		err = e
	}
	if err == nil && !strings.EqualFold(hex.EncodeToString(h.Sum(nil)), ref.SHA256) {
		err = errors.New("arquivo baixado não confere")
	}
	if err == nil {
		err = os.Rename(arq+".tmp", arq)
	}
	if err != nil {
		_ = os.Remove(arq + ".tmp")
		return err
	}
	limparCopias(pasta)
	registrar("Cópia do painel guardada: %s", ref.Arquivo)
	return nil
}

func somaArquivo(arq string) (string, error) {
	f, err := os.Open(arq)
	if err != nil {
		return "", err
	}
	defer f.Close()
	h := sha256.New()
	_, err = io.Copy(h, f)
	return hex.EncodeToString(h.Sum(nil)), err
}

func limparCopias(pasta string) {
	l, err := os.ReadDir(pasta)
	if err != nil {
		return
	}
	var n []string
	for _, e := range l {
		if reCopia.MatchString(e.Name()) {
			n = append(n, e.Name())
		}
	}
	slices.Sort(n)
	for _, x := range n[:max(0, len(n)-copiasGuardadas)] {
		_ = os.Remove(filepath.Join(pasta, x))
	}
}
