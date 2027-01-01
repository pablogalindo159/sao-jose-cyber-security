package main

import (
	"crypto/ed25519"
	"crypto/sha256"
	"encoding/base64"
	"encoding/hex"
	"errors"
	"fmt"
	"io"
	"net/http"
	"os"
	"runtime"
	"strconv"
	"strings"
	"time"
)

// Definida na compilação. Só aceita versões assinadas com a chave privada
// correspondente, que não fica no servidor do painel.
var chavePublica = ""

type Atualizacao struct {
	Versao     string `json:"versao"`
	Arquivo    string `json:"arquivo"`
	SHA256     string `json:"sha256"`
	Assinatura string `json:"assinatura"`
	Forcar     bool   `json:"forcar"` // tentar de novo onde já foi recusada
}

func textoAssinado(versao, plat, soma string) []byte {
	return []byte("sjcyber|" + versao + "|" + plat + "|" + strings.ToLower(soma))
}

func maisNova(a, b string) bool {
	x, y := strings.Split(a, "."), strings.Split(b, ".")
	if len(x) != 3 || len(y) != 3 {
		return false
	}
	for i := range 3 {
		m, e1 := strconv.Atoi(x[i])
		n, e2 := strconv.Atoi(y[i])
		if e1 != nil || e2 != nil {
			return false
		}
		if m != n {
			return m > n
		}
	}
	return false
}

func conferirAssinatura(at Atualizacao, plat, publica string) bool {
	k, e1 := hex.DecodeString(publica)
	s, e2 := base64.StdEncoding.DecodeString(at.Assinatura)
	return e1 == nil && e2 == nil && len(k) == ed25519.PublicKeySize && ed25519.Verify(k, textoAssinado(at.Versao, plat, at.SHA256), s)
}

func atualizar(base string, at Atualizacao) error {
	plat := runtime.GOOS + "-" + runtime.GOARCH
	if !maisNova(at.Versao, versao) {
		return nil
	}
	if !conferirAssinatura(at, plat, chavePublica) {
		return errors.New("atualização recusada: assinatura inválida")
	}
	if strings.ContainsAny(at.Arquivo, `/\:?#%`) {
		return errors.New("atualização recusada: nome inválido")
	}
	exe, err := os.Executable()
	if err != nil {
		return err
	}
	marca := lerMarca(exe)
	if marca.Recusada == at.Versao && !at.Forcar {
		return nil
	}
	novo, velho := exe+".novo", exe+".velho"
	h := &http.Client{Timeout: 5 * time.Minute, CheckRedirect: clienteHTTP.CheckRedirect}
	r, err := h.Get(base + "/baixar/" + at.Arquivo)
	if err != nil {
		return err
	}
	defer r.Body.Close()
	if r.StatusCode != 200 {
		return fmt.Errorf("download respondeu %d", r.StatusCode)
	}
	f, err := os.OpenFile(novo, os.O_CREATE|os.O_TRUNC|os.O_WRONLY, 0o755)
	if err != nil {
		return err
	}
	soma := sha256.New()
	_, err = io.Copy(io.MultiWriter(f, soma), io.LimitReader(r.Body, 200<<20))
	if e := f.Close(); err == nil {
		err = e
	}
	if err == nil && !strings.EqualFold(hex.EncodeToString(soma.Sum(nil)), at.SHA256) {
		err = errors.New("arquivo baixado não confere")
	}
	if err != nil {
		_ = os.Remove(novo)
		return err
	}
	if err := abreCerto(novo, at.Versao); err != nil {
		_ = os.Remove(novo)
		_ = marcaVersao{Recusada: at.Versao}.gravar(exe)
		return fmt.Errorf("a versão %s não abriu nesta máquina: %w", at.Versao, err)
	}
	_ = os.Remove(velho)
	if err := (marcaVersao{Para: at.Versao}).gravar(exe); err != nil {
		return err
	}
	if err := os.Rename(exe, velho); err != nil {
		return err
	}
	if err := os.Rename(novo, exe); err != nil {
		_ = os.Rename(velho, exe)
		return err
	}
	registrar("Atualizado para %s; reiniciando", at.Versao)
	return errReiniciar
}

var errReiniciar = errors.New("reiniciar")
