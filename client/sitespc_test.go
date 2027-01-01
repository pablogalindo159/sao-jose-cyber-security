package main

import (
	"path/filepath"
	"slices"
	"testing"
	"time"

	"github.com/miekg/dns"
)

func TestBloqueioNoPC(t *testing.T) {
	d := t.TempDir()
	antes := pastaDNS
	pastaDNS = func() string { return filepath.Join(d, "dns") }
	defer func() { pastaDNS = antes }()
	s := novoDNS("https://painel.exemplo")
	s.porta = "15353"
	var sites []string
	doh, chamadas := false, 0
	s.desviar = func(l []string, d bool) error { sites, doh, chamadas = l, d, chamadas+1; return nil }
	conf := ConfDNS{Versao: "v1", Modo: "pc", SemDoH: true, Acima: []string{"127.0.0.1"},
		Grupos:     []GrupoDNS{{ID: 1, Categorias: []string{"social"}, Bloqueados: []string{"jogo.com"}, Registro: "bloqueios"}},
		Categorias: map[string]CategoriaDNS{"social": {Dominios: []string{"instagram.com"}}}}
	s.aplicar(conf)
	if !slices.Contains(sites, "instagram.com") || !slices.Contains(sites, "jogo.com") || !slices.Contains(sites, "use-application-dns.net") || !doh {
		t.Fatalf("desvio: %v %v", sites, doh)
	}
	if e := s.situacao(); !e.OK || !slices.Equal(e.Enderecos, []string{enderecoPC}) || s.firewall {
		t.Fatalf("situação: %+v firewall=%v", e, s.firewall)
	}
	m := new(dns.Msg)
	m.SetQuestion("www.instagram.com.", dns.TypeA)
	r, _, err := (&dns.Client{Timeout: 2 * time.Second}).Exchange(m, enderecoPC+":15353")
	if err != nil {
		t.Fatal(err)
	}
	for _, x := range r.Answer {
		if a, ok := x.(*dns.A); ok && !a.A.IsUnspecified() {
			t.Fatalf("não bloqueou: %v", r)
		}
	}
	if l := s.reg.tirar(10); len(l) != 1 || l[0].Dominio != "instagram.com" {
		t.Fatalf("registro: %+v", l)
	}
	s.parar()
	if sites != nil || doh || chamadas != 2 {
		t.Fatalf("desligar não desfez: %v %v %d", sites, doh, chamadas)
	}
}
