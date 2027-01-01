package main

import (
	"errors"
	"path/filepath"
	"testing"
	"time"
)

func TestAtualizacoesDoWindows(t *testing.T) {
	arq := filepath.Join(t.TempDir(), "winupdate.json")
	solta := make(chan bool)
	var pedidos []bool
	ligado := time.Now().Add(-time.Hour)
	novo := func(falha error) *atualizadorWU {
		a := &atualizadorWU{arquivo: arq, ligadoEm: func() time.Time { return ligado },
			reiniciar: func(c bool) error { pedidos = append(pedidos, c); return nil },
			instalar: func(_ string, diz func(int, int)) ([]ItemWU, bool, error) {
				diz(0, 2)
				<-solta
				return []ItemWU{{"A", true, ""}, {"B", false, "0x1"}}, true, falha
			}}
		a.carregar()
		return a
	}
	espera := func(a *atualizadorWU, fase string) EstadoWU {
		for range 200 {
			if e := a.situacao(); e != nil && e.Fase == fase {
				return *e
			}
			time.Sleep(5 * time.Millisecond)
		}
		t.Fatalf("não chegou em %s: %+v", fase, a.situacao())
		return EstadoWU{}
	}
	lim := time.Now().Add(time.Hour).Unix()
	a := novo(nil)
	a.ajustar(&RefWU{ID: 1, Que: "todas", Reiniciar: true, Limite: time.Now().Add(-time.Minute).Unix()})
	if a.situacao() != nil {
		t.Fatal("começou fora da janela")
	}
	a.ajustar(&RefWU{ID: 1, Que: "todas", Reiniciar: true, Limite: lim})
	espera(a, "instalando")
	if !a.ocupado() {
		t.Fatal("devia estar ocupado")
	}
	solta <- true
	if e := espera(a, "reiniciando"); len(e.Itens) != 2 || !e.Falta || len(pedidos) != 1 || pedidos[0] {
		t.Fatalf("%+v %v", e, pedidos)
	}
	// Voltou do reinício.
	ligado = time.Now().Add(time.Second)
	b := novo(nil)
	if e := b.situacao(); e.Fase != "pronto" || !e.Reiniciou || e.Falta {
		t.Fatalf("%+v", e)
	}
	b.ajustar(&RefWU{ID: 1, Limite: lim}) // repetido: não roda de novo
	if b.ocupado() {
		t.Fatal("rodou duas vezes")
	}
	b.ajustar(nil)
	if b.situacao() != nil {
		t.Fatal("não limpou")
	}
	// O técnico desiste de reiniciar durante a instalação, e depois cancela na contagem.
	ligado = time.Now().Add(-time.Hour)
	b.ajustar(&RefWU{ID: 2, Reiniciar: true, Limite: lim})
	b.ajustar(&RefWU{ID: 2, Reiniciar: false, Limite: lim})
	solta <- true
	if e := espera(b, "pronto"); !e.Falta || len(pedidos) != 1 {
		t.Fatalf("%+v %v", e, pedidos)
	}
	b.ajustar(&RefWU{ID: 3, Reiniciar: true, Limite: lim})
	solta <- true
	espera(b, "reiniciando")
	b.ajustar(nil)
	if len(pedidos) != 3 || !pedidos[2] || b.situacao() != nil {
		t.Fatalf("não cancelou: %v", pedidos)
	}
	// App caiu no meio.
	c := novo(errors.New("x"))
	c.ajustar(&RefWU{ID: 4, Limite: lim})
	espera(c, "instalando")
	if e := novo(nil).situacao(); e.Fase != "erro" {
		t.Fatalf("%+v", e)
	}
	solta <- true
	if e := espera(c, "erro"); e.Erro != "x" {
		t.Fatalf("%+v", e)
	}
}
