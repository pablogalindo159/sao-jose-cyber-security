// Cria a chave de assinatura e assina as versões do app.
package main

import (
	"crypto/ed25519"
	"crypto/sha256"
	"encoding/base64"
	"encoding/hex"
	"encoding/json"
	"fmt"
	"os"
	"path/filepath"
	"strings"
)

func falha(err error) {
	if err != nil {
		fmt.Fprintln(os.Stderr, err)
		os.Exit(1)
	}
}

func main() {
	const arq = "chaves/assinatura.privada"
	b, err := os.ReadFile(arq)
	if os.IsNotExist(err) {
		_, k, e := ed25519.GenerateKey(nil)
		falha(e)
		falha(os.MkdirAll("chaves", 0o700))
		b = []byte(hex.EncodeToString(k.Seed()))
		falha(os.WriteFile(arq, b, 0o600))
	} else {
		falha(err)
	}
	s, err := hex.DecodeString(strings.TrimSpace(string(b)))
	falha(err)
	k := ed25519.NewKeyFromSeed(s)
	if len(os.Args) < 4 {
		fmt.Print(hex.EncodeToString(k.Public().(ed25519.PublicKey)))
		return
	}
	// assinar VERSAO PASTA plataforma=arquivo...
	v, pasta := os.Args[1], os.Args[2]
	sai := map[string]any{}
	for _, p := range os.Args[3:] {
		plat, nome, _ := strings.Cut(p, "=")
		c, err := os.ReadFile(filepath.Join(pasta, nome))
		falha(err)
		h := sha256.Sum256(c)
		soma := hex.EncodeToString(h[:])
		sai[plat] = map[string]string{"versao": v, "arquivo": nome, "sha256": soma, "assinatura": base64.StdEncoding.EncodeToString(ed25519.Sign(k, []byte("sjcyber|"+v+"|"+plat+"|"+soma)))}
	}
	j, _ := json.MarshalIndent(sai, "", "  ")
	falha(os.WriteFile(filepath.Join(pasta, "versao.json"), j, 0o644))
}
