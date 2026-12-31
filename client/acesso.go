package main

import (
	"context"
	"encoding/base64"
	"encoding/json"
	"errors"
	"os"
	"os/exec"
	"path/filepath"
	"regexp"
	"strings"
	"time"
)

// Nome do acesso remoto com a nossa marca (RustDesk gerado com outro nome).
// O nome define a pasta e o executável, então muda junto com o instalador.
const nomeRemoto = "InfoSaoJoseRemoto"

// Prefere o programa com a nossa marca; sem ele, usa o RustDesk comum.
func escolherRemoto(programas string) string {
	p := filepath.Join(programas, nomeRemoto, nomeRemoto+".exe")
	if _, err := os.Stat(p); err == nil {
		return p
	}
	return filepath.Join(programas, "RustDesk", "rustdesk.exe")
}

type ConfRustDesk struct {
	Host string `json:"host"`
	Key  string `json:"key"`
}

func rustdesk(a ...string) (string, error) {
	p := caminhoRustDesk()
	if _, err := os.Stat(p); err != nil {
		return "", errors.New("o acesso remoto não está instalado nesta máquina")
	}
	ctx, f := context.WithTimeout(context.Background(), 25*time.Second)
	defer f()
	b, err := exec.CommandContext(ctx, p, a...).Output()
	return strings.TrimSpace(string(b)), err
}

var reIDRustDesk = regexp.MustCompile(`(?m)^\s*([A-Za-z0-9_-]{6,32})\s*$`)

func idRustDesk() string {
	s, err := rustdesk("--get-id")
	if err != nil {
		return ""
	}
	if m := reIDRustDesk.FindStringSubmatch(s); m != nil {
		return m[1]
	}
	return ""
}

// O RustDesk recebe a configuração como JSON em base64 com o texto invertido.
func textoConfRustDesk(c ConfRustDesk) string {
	b, _ := json.Marshal(map[string]string{"host": c.Host, "relay": c.Host, "api": "", "key": c.Key})
	r := []byte(base64.RawURLEncoding.EncodeToString(b))
	for i, j := 0, len(r)-1; i < j; i, j = i+1, j-1 {
		r[i], r[j] = r[j], r[i]
	}
	return string(r)
}

func configurarRustDesk(c ConfRustDesk) bool {
	if c.Host == "" {
		return false
	}
	_, err := rustdesk("--config", textoConfRustDesk(c))
	return err == nil
}

var reSenhaRemota = regexp.MustCompile(`^[A-Za-z0-9]{12,64}$`)

func senhaRustDesk(s string) error {
	if !reSenhaRemota.MatchString(s) {
		return errors.New("senha inválida")
	}
	r, err := rustdesk("--password", s)
	if err != nil {
		return err
	}
	return respostaSenha(r)
}

// Ele termina sem erro mesmo quando recusa a troca: o motivo vem só no texto.
func respostaSenha(r string) error {
	if r == "" || strings.Contains(r, "Done!") {
		return nil
	}
	return errors.New("o acesso remoto não aceitou a senha: " + r)
}
