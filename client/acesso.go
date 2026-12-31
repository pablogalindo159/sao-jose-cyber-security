package main

import (
	"context"
	"encoding/base64"
	"encoding/json"
	"errors"
	"os"
	"os/exec"
	"regexp"
	"strings"
	"time"
)

type ConfRustDesk struct {
	Host string `json:"host"`
	Key  string `json:"key"`
}

func rustdesk(a ...string) (string, error) {
	p := caminhoRustDesk()
	if _, err := os.Stat(p); err != nil {
		return "", errors.New("o RustDesk não está instalado nesta máquina")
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
	_, err := rustdesk("--password", s)
	return err
}
