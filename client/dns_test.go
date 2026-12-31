package main

import (
	"bytes"
	"compress/gzip"
	"crypto/sha256"
	"encoding/hex"
	"encoding/json"
	"net"
	"net/http"
	"net/http/httptest"
	"net/netip"
	"os"
	"path/filepath"
	"strings"
	"sync/atomic"
	"testing"
	"time"

	"github.com/miekg/dns"
)

func zipar(t string) ([]byte, string) {
	var b bytes.Buffer
	z := gzip.NewWriter(&b)
	_, _ = z.Write([]byte(t))
	_ = z.Close()
	h := sha256.Sum256(b.Bytes())
	return b.Bytes(), hex.EncodeToString(h[:])
}

type falsoDNS struct {
	n  atomic.Int32
	so atomic.Bool
}

func (f *falsoDNS) ServeDNS(w dns.ResponseWriter, q *dns.Msg) {
	f.n.Add(1)
	if f.so.Load() {
		return
	}
	m := new(dns.Msg)
	m.SetReply(q)
	nome := q.Question[0].Name
	switch {
	case strings.HasPrefix(nome, "virus."):
		x, _ := dns.NewRR(nome + " 60 IN A 0.0.0.0")
		m.Answer = append(m.Answer, x)
	case strings.HasPrefix(nome, "grande."):
		for i := range 100 {
			x, _ := dns.NewRR(nome + " 60 IN A 10.0.0." + string(rune('0'+i%10)))
			m.Answer = append(m.Answer, x)
		}
		if _, udp := w.RemoteAddr().(*net.UDPAddr); udp {
			m.Truncate(512)
		}
	case strings.HasPrefix(nome, "naoexiste."):
		m.Rcode = dns.RcodeNameError
	default:
		x, _ := dns.NewRR(nome + " 60 IN A 203.0.113.7")
		m.Answer = append(m.Answer, x)
	}
	_ = w.WriteMsg(m)
}

func ligarFalso(t *testing.T) (*falsoDNS, string) {
	f := &falsoDNS{}
	pc, err := net.ListenPacket("udp4", "127.0.0.1:0")
	if err != nil {
		t.Fatal(err)
	}
	l, err := net.Listen("tcp4", pc.LocalAddr().String())
	if err != nil {
		t.Fatal(err)
	}
	u, c := &dns.Server{PacketConn: pc, Handler: f}, &dns.Server{Listener: l, Handler: f}
	go u.ActivateAndServe()
	go c.ActivateAndServe()
	t.Cleanup(func() { pc.Close(); l.Close() })
	return f, pc.LocalAddr().String()
}

func portaLivre(t *testing.T) string {
	l, err := net.Listen("tcp4", "127.0.0.1:0")
	if err != nil {
		t.Fatal(err)
	}
	defer l.Close()
	_, p, _ := net.SplitHostPort(l.Addr().String())
	return p
}

func pergunta(t *testing.T, end, nome, rede string) *dns.Msg {
	t.Helper()
	m := new(dns.Msg)
	m.SetQuestion(dns.Fqdn(nome), dns.TypeA)
	r, _, err := (&dns.Client{Net: rede, Timeout: 8 * time.Second}).Exchange(m, end)
	if err != nil {
		t.Fatalf("%s: %v", nome, err)
	}
	return r
}

func TestDNSPontaAPonta(t *testing.T) {
	d := t.TempDir()
	antes := pastaDNS
	pastaDNS = func() string { return filepath.Join(d, "dns") }
	defer func() { pastaDNS = antes }()
	falso, cima := ligarFalso(t)
	lista, hash := zipar("cassino.com\naposta.net\n")
	conf := ConfDNS{Versao: "v1", Acima: []string{"127.0.0.1"}, Grupos: []GrupoDNS{{ID: 1, Categorias: []string{"perigosos", "apostas"}, Bloqueados: []string{"proibido.com.br"}, Permitidos: []string{"bom.cassino.com"}, Registro: "tudo"}},
		Categorias: map[string]CategoriaDNS{"perigosos": {}, "apostas": {Dominios: []string{"bet.br"}, Lista: hash}}}
	var recebidos []ItemReg
	quebrada := atomic.Bool{}
	quebrada.Store(true)
	h := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		if r.Header.Get("Authorization") != "Bearer tk" {
			w.WriteHeader(401)
			return
		}
		switch r.URL.Path {
		case "/api/v1/dns/config":
			_ = json.NewEncoder(w).Encode(conf)
		case "/api/v1/dns/listas/" + hash:
			if quebrada.Load() {
				_, _ = w.Write([]byte("lixo"))
			} else {
				_, _ = w.Write(lista)
			}
		case "/api/v1/dns/registros":
			var x struct{ Itens []ItemReg }
			_ = json.NewDecoder(r.Body).Decode(&x)
			recebidos = append(recebidos, x.Itens...)
			_, _ = w.Write([]byte("{}"))
		}
	}))
	defer h.Close()
	c := &Config{Servidor: h.URL, Token: "tk"}
	s := novoDNS(h.URL)
	s.porta = portaLivre(t)
	s.enderecos = func() (string, []string) { return "127.0.0.1", []string{"127.0.0.1"} }
	defer s.parar()
	usarCima := func() { r := *s.regras.Load(); r.acima = []string{cima}; s.regras.Store(&r) }

	if err := s.atualizar(c, &RefDNS{"v1"}); err == nil {
		t.Fatal("lista adulterada foi aceita")
	}
	if e := s.situacao(); e.OK || !strings.Contains(e.Erro, "apostas") {
		t.Fatalf("deveria avisar a lista que falta: %+v", e)
	}
	quebrada.Store(false)
	if err := s.atualizar(c, &RefDNS{"v1"}); err != nil {
		t.Fatal(err)
	}
	usarCima()
	end := "127.0.0.1:" + s.porta
	if e := s.situacao(); !e.OK || len(e.Enderecos) != 1 {
		t.Fatalf("%+v", e)
	}
	for nome, bloqueado := range map[string]bool{"www.google.com": false, "cassino.com": true, "WWW.Cassino.com": true, "bom.cassino.com": false, "meucassino.com": false, "blaze.bet.br": true, "x.proibido.com.br": true, "use-application-dns.net": true, "virus.exemplo.com": true, "servidor": true, "impressora.local": true} {
		r := pergunta(t, end, nome, "udp")
		if (r.Rcode == dns.RcodeNameError || zerado(r)) != bloqueado {
			t.Errorf("%s: %s", nome, dns.RcodeToString[r.Rcode])
		}
	}
	// Repetida sai da memória, mesmo com maiúsculas.
	n := falso.n.Load()
	pergunta(t, end, "WWW.GOOGLE.com", "tcp")
	if falso.n.Load() != n {
		t.Error("não usou o cache")
	}
	if r := pergunta(t, end, "grande.com", "tcp"); len(r.Answer) != 100 {
		t.Errorf("resposta grande por TCP: %d", len(r.Answer))
	}
	if r := pergunta(t, end, "grande.com", "udp"); !r.Truncated || len(r.Answer) > 30 {
		t.Errorf("UDP deveria vir cortado: %v %d", r.Truncated, r.Len())
	}
	s.enviarRegistros(c)
	achou := map[string]string{}
	for _, x := range recebidos {
		achou[x.Dominio] = x.Categoria
	}
	if achou["google.com"] != "" || achou["cassino.com"] != "" && achou["cassino.com"] != "apostas" || achou["blaze.bet.br"] != "apostas" || achou["proibido.com.br"] != "proprios" || achou["exemplo.com"] != "perigosos" {
		t.Errorf("registros: %v", achou)
	}
	if _, ok := achou["google.com"]; !ok {
		t.Error("faltou o acesso liberado")
	}
	if _, ok := achou["use-application-dns.net"]; ok {
		t.Error("sinal técnico não é acesso")
	}
	// Internet caiu: resposta já conhecida continua, mesmo vencida.
	falso.so.Store(true)
	s.cache.mu.Lock()
	for k, i := range s.cache.m {
		i.em = i.em.Add(-2 * time.Hour)
		s.cache.m[k] = i
	}
	s.cache.mu.Unlock()
	if r := pergunta(t, end, "www.google.com", "udp"); len(r.Answer) != 1 {
		t.Error("não usou a resposta guardada")
	}
	if r := pergunta(t, end, "novo.com", "udp"); r.Rcode != dns.RcodeServerFailure {
		t.Error("deveria dar falha")
	}
	falso.so.Store(false)
	// Máquina desautorizada não pode deixar o cliente sem internet, nem continuar registrando.
	s.repassar.Store(true)
	if r := pergunta(t, end, "cassino.com", "udp"); len(r.Answer) != 1 {
		t.Error("deveria só repassar")
	}
	if l := s.reg.tirar(10); len(l) != 0 {
		for _, x := range l {
			if x.Dominio == "cassino.com" {
				t.Error("registrou sem autorização")
			}
		}
	}
	s.repassar.Store(false)
	// Reinício sem painel: volta com a configuração gravada.
	s.parar()
	h.Close()
	s2 := novoDNS(h.URL)
	s2.porta, s2.enderecos = s.porta, s.enderecos
	s2.carregar()
	defer s2.parar()
	if r := pergunta(t, end, "cassino.com", "udp"); r.Rcode != dns.RcodeNameError {
		t.Error("não bloqueou depois de reiniciar")
	}
	if err := s2.atualizar(c, nil); err != nil {
		t.Fatal(err)
	}
	if _, err := os.Stat(pastaDNS()); err == nil {
		t.Error("desligar deveria apagar a configuração")
	}
	if s2.situacao() != nil {
		t.Error("deveria estar desligado")
	}
}

func TestDNSPortaOcupada(t *testing.T) {
	pc, _ := net.ListenPacket("udp4", "127.0.0.1:0")
	defer pc.Close()
	s := novoDNS("https://painel")
	_, s.porta, _ = net.SplitHostPort(pc.LocalAddr().String())
	s.enderecos = func() (string, []string) { return "127.0.0.1", []string{"127.0.0.1"} }
	s.regras.Store(&regrasDNS{})
	s.iniciar()
	defer s.parar()
	if e := s.situacao(); e.OK || !strings.Contains(e.Erro, "Porta 53 ocupada") {
		t.Fatalf("%+v", e)
	}
}

func TestRegrasDNS(t *testing.T) {
	r := montarRegras(ConfDNS{Internos: []InternoDNS{{"empresa.local", "192.168.0.10"}}, Grupos: []GrupoDNS{
		{ID: 1, Categorias: []string{"redes"}, Livre: &JanelaDNS{Dias: []int{1, 2, 3, 4, 5}, De: "12:00", Ate: "13:00", Categorias: []string{"redes"}}},
		{ID: 2, Faixas: []string{"192.168.0.0/24"}}, {ID: 3, Faixas: []string{"192.168.0.50"}}, {ID: 4, Faixas: []string{"erro"}},
	}, Categorias: map[string]CategoriaDNS{"redes": {Dominios: []string{"facebook.com"}}}}, t.TempDir())
	for ip, id := range map[string]int{"10.0.0.1": 1, "192.168.0.7": 2, "192.168.0.50": 3} {
		if g := r.grupo(netip.MustParseAddr(ip)); g.conf.ID != id {
			t.Errorf("%s caiu no grupo %d", ip, g.conf.ID)
		}
	}
	g := &r.grupos[0]
	for quando, b := range map[string]bool{"2027-01-04 11:59": true, "2027-01-04 12:00": false, "2027-01-04 13:00": true, "2027-01-03 12:30": true} {
		x, _ := time.Parse("2006-01-02 15:04", quando)
		if ok, _ := r.decidir(g, "www.facebook.com", x); ok != b {
			t.Errorf("%s: %v", quando, ok)
		}
	}
	g.de, g.ate = 22*60, 2*60 // sexta 22h até sábado 2h
	for quando, b := range map[string]bool{"2027-01-08 23:00": false, "2027-01-09 01:00": false, "2027-01-09 23:00": true, "2027-01-04 01:00": true} {
		x, _ := time.Parse("2006-01-02 15:04", quando)
		if ok, _ := r.decidir(g, "facebook.com", x); ok != b {
			t.Errorf("noite %s: %v", quando, ok)
		}
	}
	if r.interno("srv.empresa.local") != "192.168.0.10:53" || r.interno("10.0.168.192.in-addr.arpa") != "192.168.0.10:53" || r.interno("google.com") != "" || r.interno("8.8.8.8.in-addr.arpa") != "" {
		t.Error("domínio interno")
	}
	for ip, ok := range map[string]bool{"8.8.8.8:5": false, "192.168.1.1:5": true, "[::ffff:10.0.0.1]:5": true, "100.64.0.1:5": false} {
		a, _ := net.ResolveUDPAddr("udp", ip)
		if _, p := clientePermitido(a); p != ok {
			t.Errorf("%s: %v", ip, p)
		}
	}
}
