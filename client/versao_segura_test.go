package main

import (
	"crypto/sha256"
	"encoding/hex"
	"errors"
	"fmt"
	"net/http"
	"net/http/httptest"
	"os"
	"os/exec"
	"path/filepath"
	"runtime"
	"testing"
)

func TestVersaoQueNaoFuncionaVolta(t *testing.T) {
	exe := filepath.Join(t.TempDir(), "app.exe")
	por := func(n, s string) {
		if err := os.WriteFile(n, []byte(s), 0o600); err != nil {
			t.Fatal(err)
		}
	}
	le := func(n string) string { b, _ := os.ReadFile(n); return string(b) }
	por(exe, "nova")
	por(exe+".velho", "antiga")
	if err := (marcaVersao{Para: versao}).gravar(exe); err != nil {
		t.Fatal(err)
	}
	for i := range maxInicios {
		if err := conferirVersao(exe); err != nil {
			t.Fatalf("início %d: %v", i, err)
		}
	}
	if err := conferirVersao(exe); !errors.Is(err, errReiniciar) {
		t.Fatalf("deveria voltar: %v", err)
	}
	if le(exe) != "antiga" || lerMarca(exe).Recusada != versao {
		t.Fatalf("%q %+v", le(exe), lerMarca(exe))
	}
	// Aprovada depois do primeiro contato: guarda nada.
	por(exe, "nova")
	por(exe+".velho", "antiga")
	_ = marcaVersao{Para: versao, Recusada: versao}.gravar(exe)
	_ = conferirVersao(exe)
	aprovarVersao(exe)
	if le(exe+".velho") != "" || lerMarca(exe) != (marcaVersao{}) {
		t.Fatalf("não aprovou: %+v", lerMarca(exe))
	}
}

func TestProgramaBaixadoPrecisaAbrir(t *testing.T) {
	d := t.TempDir()
	lixo := filepath.Join(d, "sjcyber.exe.novo")
	if err := os.WriteFile(lixo, []byte("lixo"), 0o755); err != nil {
		t.Fatal(err)
	}
	if abreCerto(lixo, versao) == nil {
		t.Fatal("aceitou arquivo que não abre")
	}
	_ = os.Remove(lixo)
	if b, err := exec.Command("go", "build", "-o", lixo, ".").CombinedOutput(); err != nil {
		t.Skipf("sem compilador: %s", b)
	}
	if err := abreCerto(lixo, versao); err != nil {
		t.Fatal(runtime.GOOS, err)
	}
	if abreCerto(lixo, "9.9.9") == nil {
		t.Fatal("aceitou outra versão")
	}
}

func TestCopiaDoPainel(t *testing.T) {
	dados := "cifrado"
	h := sha256.Sum256([]byte(dados))
	s := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) { fmt.Fprint(w, dados) }))
	defer s.Close()
	p := filepath.Join(t.TempDir(), "copias")
	c := &Config{Servidor: s.URL, Token: "t"}
	for i := range 16 {
		if err := baixarCopia(c, RefCopia{fmt.Sprintf("sjcyber-202601%02d-0200.tar.gpg", i+1), hex.EncodeToString(h[:])}, p); err != nil {
			t.Fatal(err)
		}
	}
	l, _ := os.ReadDir(p)
	if len(l) != copiasGuardadas || l[0].Name() != "sjcyber-20260103-0200.tar.gpg" {
		t.Fatal(len(l), l[0].Name())
	}
	if baixarCopia(c, RefCopia{"sjcyber-20260120-0200.tar.gpg", "00"}, p) == nil || baixarCopia(c, RefCopia{"../x", "00"}, p) == nil {
		t.Fatal("aceitou arquivo errado")
	}
}

func TestDiscosFisicos(t *testing.T) {
	n, z := -1, 0
	l := arrumarDiscos([]DiscoFisico{{}, {Nome: "SSD", Desgaste: &n, Temperatura: &z}})
	if len(l) != 1 || l[0].Desgaste != nil || l[0].Temperatura != nil {
		t.Fatalf("%+v", l)
	}
	r := discosFisicos()
	t.Logf("discos: %+v", r)
	if runtime.GOOS == "windows" && len(r) == 0 {
		t.Fatal("o Windows não informou nenhum disco")
	}
}
