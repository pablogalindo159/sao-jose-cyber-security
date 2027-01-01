package main

import (
	"crypto/rand"
	"errors"
	"fmt"
	"net/netip"
	"os"
	"path/filepath"
	"slices"
	"strings"
	"sync"
	"sync/atomic"
	"testing"
	"time"
)

type redeFalsa struct {
	mu        sync.Mutex
	isolada   bool
	bloqueios []string
	falha     error
}

func protecaoTeste(t *testing.T) (*Protecao, *redeFalsa) {
	d := t.TempDir()
	antes := pastaProtecao
	pastaProtecao = func() string { return filepath.Join(d, "protecao") }
	f := &redeFalsa{}
	p := novaProtecao("http://127.0.0.1:9")
	p.desligar = func(string) error { t.Error("não deveria desligar"); return nil }
	p.isolar = func(ips []netip.Addr, porta int) error {
		f.mu.Lock()
		defer f.mu.Unlock()
		if len(ips) != 1 || porta != 9 {
			t.Errorf("painel: %v %d", ips, porta)
		}
		f.isolada = f.falha == nil
		return f.falha
	}
	p.liberar = func() error { f.mu.Lock(); defer f.mu.Unlock(); f.isolada = false; return nil }
	p.bloquear = func(l []string) error { f.mu.Lock(); defer f.mu.Unlock(); f.bloqueios = l; return nil }
	t.Cleanup(func() { p.encerrar(); pastaProtecao = antes })
	return p, f
}

func (f *redeFalsa) estado() bool { f.mu.Lock(); defer f.mu.Unlock(); return f.isolada }

func esperar(t *testing.T, oque string, f func() bool) {
	t.Helper()
	for range 100 {
		if f() {
			return
		}
		time.Sleep(100 * time.Millisecond)
	}
	t.Fatal("não aconteceu: " + oque)
}

func documentos(t *testing.T, pasta string, n int) []string {
	r := []string{}
	for i := range n {
		p := filepath.Join(pasta, fmt.Sprintf("sub%d", i%5), fmt.Sprintf("nota %d.pdf", i))
		_ = os.MkdirAll(filepath.Dir(p), 0o755)
		if err := os.WriteFile(p, []byte("%PDF-1.7 conteudo normal"), 0o644); err != nil {
			t.Fatal(err)
		}
		r = append(r, p)
	}
	return r
}

// No Windows, a pasta temporária fica em AppData, que o vigia ignora de propósito.
func pastaComum(t *testing.T) string {
	if plataforma != "windows" {
		return t.TempDir()
	}
	d, err := os.MkdirTemp(`C:\`, "sj-teste")
	if err != nil {
		t.Fatal(err)
	}
	t.Cleanup(func() { _ = os.RemoveAll(d) })
	return d
}

func TestRansomwareIsolaEVolta(t *testing.T) {
	p, f := protecaoTeste(t)
	d := pastaComum(t)
	docs := documentos(t, d, 60)
	conf := &ConfProtecao{Ransomware: "isolar", Pastas: []string{d}}
	p.ajustar(conf, nil)
	time.Sleep(500 * time.Millisecond)
	// Trabalho normal: salvar, copiar, compactar e apagar não disparam.
	for i, x := range docs {
		_ = os.WriteFile(x, []byte("%PDF-1.7 editado de novo"), 0o644)
		if i < 40 {
			_ = os.WriteFile(x+".tmp", []byte("x"), 0o644)
			_ = os.Rename(x+".tmp", filepath.Join(d, fmt.Sprintf("copia%d.pdf", i)))
		}
	}
	_ = os.Remove(filepath.Join(d, nomesIscas[0]))
	time.Sleep(4 * time.Second)
	if f.estado() {
		t.Fatal("isolou com uso normal")
	}
	if _, err := os.Stat(filepath.Join(d, nomesIscas[0])); err != nil {
		t.Error("isca apagada deveria voltar")
	}
	// Ransomware que troca a extensão.
	ini := time.Now()
	for _, x := range docs {
		b := make([]byte, 64)
		_, _ = rand.Read(b)
		_ = os.WriteFile(x, b, 0o644)
		_ = os.Rename(x, x+".lockz")
	}
	esperar(t, "isolamento", f.estado)
	if x := time.Since(ini); x > 3*time.Second {
		t.Errorf("demorou %s", x)
	}
	e := p.situacao(nil)
	if !e.Isolada || !e.Local || len(p.tirarEventos()) != 1 {
		t.Fatalf("%+v", e)
	}
	// Resposta de antes do isolamento não pode desfazer.
	p.ajustar(conf, &EstadoProtecao{Isolada: false})
	if !f.estado() {
		t.Fatal("resposta atrasada desfez o isolamento")
	}
	sim := *conf
	sim.Isolar = true
	p.ajustar(&sim, e)
	if p.situacao(nil).Local {
		t.Error("o painel já sabe")
	}
	// Reinício: continua isolada.
	q := novaProtecao(p.painel)
	g := &redeFalsa{}
	q.isolar = func([]netip.Addr, int) error { g.isolada = true; return nil }
	q.liberar, q.bloquear = p.liberar, p.bloquear
	q.carregar()
	q.encerrar()
	if !g.isolada {
		t.Error("deveria continuar isolada depois de reiniciar")
	}
	// Voltar pelo painel.
	p.ajustar(conf, p.situacao(nil))
	if f.estado() || p.situacao(nil).Isolada {
		t.Error("deveria voltar ao normal")
	}
	p.ajustar(nil, nil)
	if _, err := os.Stat(filepath.Join(d, nomesIscas[1])); err == nil {
		t.Error("desligar deveria tirar as iscas")
	}
}

func TestDesligaSoSeContinuar(t *testing.T) {
	antes := esperaAposIsolar
	esperaAposIsolar = 2 * time.Second
	t.Cleanup(func() { esperaAposIsolar = antes })
	ataque := func(l []string, ext string) {
		for _, x := range l {
			b := make([]byte, 64)
			_, _ = rand.Read(b)
			_ = os.WriteFile(x, b, 0o644)
			_ = os.Rename(x, x+ext)
		}
	}
	preparar := func(t *testing.T, desligar bool) (*Protecao, *redeFalsa, []string, *atomic.Int32) {
		p, f := protecaoTeste(t)
		var n atomic.Int32
		p.desligar = func(string) error { n.Add(1); return nil }
		d := pastaComum(t)
		docs := documentos(t, d, 150)
		p.ajustar(&ConfProtecao{Ransomware: "isolar", Desligar: desligar, Pastas: []string{d}}, nil)
		time.Sleep(500 * time.Millisecond)
		ataque(docs[:50], ".lockz")
		esperar(t, "isolamento", f.estado)
		return p, f, docs, &n
	}
	t.Run("parou", func(t *testing.T) {
		p, _, docs, n := preparar(t, true)
		// O que já vinha pela rede termina dentro da espera; depois, só trabalho normal.
		ataque(docs[50:80], ".lockz")
		time.Sleep(3 * time.Second)
		for _, x := range docs[80:] {
			_ = os.WriteFile(x, []byte("%PDF-1.7 salvo depois"), 0o644)
		}
		time.Sleep(4 * time.Second)
		if n.Load() != 0 || p.g.Desligou != "" {
			t.Fatal("desligou sem a criptografia continuar")
		}
	})
	t.Run("continuou", func(t *testing.T) {
		p, f, docs, n := preparar(t, true)
		p.tirarEventos()
		time.Sleep(3 * time.Second)
		ataque(docs[50:100], ".lockz")
		esperar(t, "desligamento", func() bool { return n.Load() == 1 })
		ev := p.tirarEventos()
		if len(ev) != 1 || ev[0].Tipo != "ransomware_desligou" {
			t.Fatalf("%+v", ev)
		}
		// Ao ligar de novo: isolada, avisa e não desliga outra vez.
		p.encerrar()
		q := novaProtecao(p.painel)
		q.isolar, q.liberar, q.bloquear, q.desligar = p.isolar, p.liberar, p.bloquear, p.desligar
		q.carregar()
		defer q.encerrar()
		if ev := q.tirarEventos(); len(ev) != 1 || ev[0].Tipo != "ransomware_desligou" {
			t.Fatalf("%+v", ev)
		}
		time.Sleep(500 * time.Millisecond)
		ataque(docs[100:], ".lockz")
		time.Sleep(5 * time.Second)
		if n.Load() != 1 || !f.estado() {
			t.Fatalf("desligou %d vezes", n.Load())
		}
		// Liberada pelo painel, a proteção volta inteira.
		e := q.situacao(nil)
		e.Local = false
		q.ajustar(&q.g.Conf, e)
		if q.g.Desligou != "" || q.g.Isolada {
			t.Error("liberar deveria limpar")
		}
	})
	t.Run("opcao desligada", func(t *testing.T) {
		_, _, docs, n := preparar(t, false)
		time.Sleep(3 * time.Second)
		ataque(docs[50:], ".lockz")
		time.Sleep(4 * time.Second)
		if n.Load() != 0 {
			t.Fatal("desligou sem a opção")
		}
	})
}

func TestIscaEConteudoEmbaralhado(t *testing.T) {
	for nome, ataque := range map[string]func(d string, docs []string){
		"isca regravada": func(d string, _ []string) { _ = os.WriteFile(filepath.Join(d, nomesIscas[0]), []byte("xxxx"), 0o644) },
		"isca renomeada": func(d string, _ []string) {
			_ = os.Rename(filepath.Join(d, nomesIscas[1]), filepath.Join(d, nomesIscas[1]+".enc"))
		},
		"mesmo nome, conteúdo trocado": func(_ string, docs []string) {
			for _, x := range docs {
				b := make([]byte, 64)
				_, _ = rand.Read(b)
				_ = os.WriteFile(x, b, 0o644)
			}
		},
		"bilhete em várias pastas": func(d string, _ []string) {
			for i := range 5 {
				_ = os.WriteFile(filepath.Join(d, fmt.Sprintf("sub%d", i), "HOW_TO_DECRYPT.txt"), []byte("pague"), 0o644)
			}
		},
	} {
		t.Run(nome, func(t *testing.T) {
			p, f := protecaoTeste(t)
			d := pastaComum(t)
			docs := documentos(t, d, 50)
			p.ajustar(&ConfProtecao{Ransomware: "avisar", Pastas: []string{d}}, nil)
			time.Sleep(400 * time.Millisecond)
			ataque(d, docs)
			var l []Evento
			esperar(t, nome, func() bool { l = append(l, p.tirarEventos()...); return len(l) > 0 })
			if f.estado() {
				t.Error("no modo avisar não pode isolar")
			}
			t.Log(l[0].Detalhe)
		})
	}
}

func TestBloqueioRecusaIntocaveisELiberaLocal(t *testing.T) {
	p, f := protecaoTeste(t)
	meu := ""
	for _, r := range redes() {
		for _, x := range r.IPs {
			if !strings.Contains(x, ":") {
				meu = x
			}
		}
	}
	p.ajustar(&ConfProtecao{Ransomware: "isolar", Isolar: true, Bloqueios: []string{"203.0.113.9", "127.0.0.1", meu, "lixo"}}, nil)
	if !slices.Equal(f.bloqueios, []string{"203.0.113.9"}) || p.situacao(nil).Erro == "" {
		t.Errorf("%v %+v", f.bloqueios, p.situacao(nil))
	}
	if !f.estado() {
		t.Fatal("deveria isolar a pedido")
	}
	_ = os.WriteFile(pedidoLiberar(), nil, 0o600)
	p.tique()
	e := p.situacao(nil)
	if f.estado() || !e.Liberada {
		t.Fatal("liberação local")
	}
	// Enquanto o painel não souber, não pode isolar de novo.
	p.ajustar(&ConfProtecao{Ransomware: "isolar", Isolar: true}, &EstadoProtecao{Isolada: true})
	if f.estado() {
		t.Error("isolou de novo antes de o painel saber")
	}
	f.falha = errors.New("sem firewall")
	p.ransomware("teste")
	if e := p.situacao(nil); e.Isolada || !strings.Contains(e.Erro, "sem firewall") {
		t.Errorf("%+v", e)
	}
}
