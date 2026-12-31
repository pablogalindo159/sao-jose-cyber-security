package main

import (
	"os"
	"path/filepath"
	"testing"
	"time"
)

// Usa a auditoria do Windows de verdade; precisa de administrador. Roda no GitHub com SJ_WINDOWS_REAL=1.
func TestAuditoriaReal(t *testing.T) {
	if os.Getenv("SJ_WINDOWS_REAL") == "" {
		t.Skip()
	}
	d, err := filepath.EvalSymlinks(t.TempDir())
	if err != nil {
		t.Fatal(err)
	}
	antes := politicaLigada()
	if err := configurarAuditoria([]string{d}); err != nil {
		t.Fatal(err)
	}
	_, ini, err := consultarAuditoria(0, true)
	if err != nil || ini == 0 {
		t.Fatal(ini, err)
	}
	p := func(n string) string { return filepath.Join(d, n) }
	for _, n := range []string{"João apagado.txt", "alterado.txt", "velho.txt"} {
		if err := os.WriteFile(p(n), []byte("x"), 0o600); err != nil {
			t.Fatal(err)
		}
	}
	_ = os.Remove(p("João apagado.txt"))
	_ = os.Rename(p("velho.txt"), p("novo.txt"))
	time.Sleep(3 * time.Second)
	l, _, err := consultarAuditoria(ini, false)
	if err != nil {
		t.Fatal(err)
	}
	a := novoAuditor()
	a.ligado, a.pastas = true, []string{d}
	a.receber(l)
	a.concluir(time.Now().Add(time.Minute))
	r := map[string]string{}
	for _, i := range a.fila {
		t.Logf("%+v", i)
		r[filepath.Base(i.Caminho)] += i.Acao + " "
		if i.Usuario == "" {
			t.Error("sem usuário")
		}
	}
	if r["João apagado.txt"] != "apagado " || r["alterado.txt"] != "alterado " || r["velho.txt"] != "movido " {
		t.Errorf("%d eventos lidos: %v", len(l), r)
	}
	if err := configurarAuditoria(nil); err != nil {
		t.Error(err)
	}
	if politicaLigada() != antes {
		t.Error("não voltou a política anterior")
	}
	if _, err := os.Stat(pastaAuditoria()); !os.IsNotExist(err) {
		t.Error("deixou arquivos para trás")
	}
}
