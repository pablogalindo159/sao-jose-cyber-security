package main

import (
	"errors"
	"fmt"
	"net"
	"net/netip"
	"net/url"
	"slices"
	"strings"
	"sync"
	"sync/atomic"
	"time"

	"github.com/miekg/dns"
)

// Servidor DNS da rede do cliente. Regras e listas vêm do painel e ficam gravadas:
// se o painel ou a internet caírem, o bloqueio continua com a última configuração.

type EstadoDNS struct {
	OK         bool     `json:"ok"`
	Erro       string   `json:"erro,omitempty"`
	Enderecos  []string `json:"enderecos"`
	Versao     string   `json:"versao"`
	Consultas  uint64   `json:"consultas"`
	Bloqueadas uint64   `json:"bloqueadas"`
	Falhas     uint64   `json:"falhas"`
}

type ouvinte struct{ udp, tcp *dns.Server }

type ServidorDNS struct {
	porta     string
	enderecos func() (principal string, todos []string)
	painel    string // nome do painel: nunca é bloqueado
	regras    atomic.Pointer[regrasDNS]
	repassar  atomic.Bool // máquina desautorizada: resolve sem bloquear nem registrar
	cache     cacheDNS
	reg       registroDNS

	consultas, bloqueadas, falhas atomic.Uint64
	ultimoOK                      atomic.Int64
	vagas                         chan struct{}
	baixando                      atomic.Bool

	mu       sync.Mutex
	ouvindo  map[string]*ouvinte
	erro     string
	fim      chan struct{}
	firewall bool

	desviar func(sites []string, semDoH bool) error // trocado nos testes
}

// Endereço só desta máquina. Fora do 127.0.0.1 para não disputar com outro programa.
const enderecoPC = "127.0.0.53"

func (s *ServidorDNS) soPC() bool {
	r := s.regras.Load()
	return r != nil && r.conf.Modo == "pc"
}

func novoDNS(servidor string) *ServidorDNS {
	s := &ServidorDNS{porta: "53", enderecos: enderecosPrivados, vagas: make(chan struct{}, 1000), ouvindo: map[string]*ouvinte{}, desviar: desviarSites}
	if u, err := url.Parse(servidor); err == nil {
		s.painel = strings.ToLower(u.Hostname())
	}
	return s
}

// Só endereços de rede interna: o DNS nunca atende a internet.
func enderecosPrivados() (string, []string) {
	var todos []string
	for _, r := range redes() {
		for _, t := range r.IPs {
			if a, err := netip.ParseAddr(t); err == nil && a.Is4() && a.IsPrivate() {
				todos = append(todos, t)
			}
		}
	}
	principal := ""
	if c, err := net.Dial("udp4", "1.1.1.1:53"); err == nil {
		principal, _, _ = net.SplitHostPort(c.LocalAddr().String())
		c.Close()
	}
	if !slices.Contains(todos, principal) {
		principal = ""
	}
	return principal, todos
}

func clientePermitido(a net.Addr) (netip.Addr, bool) {
	ap, err := netip.ParseAddrPort(a.String())
	if err != nil {
		return netip.Addr{}, false
	}
	ip := ap.Addr().Unmap()
	return ip, ip.IsPrivate() || ip.IsLoopback() || ip.IsLinkLocalUnicast()
}

func (s *ServidorDNS) iniciar() {
	s.mu.Lock()
	defer s.mu.Unlock()
	if s.fim != nil {
		return
	}
	s.fim = make(chan struct{})
	s.ultimoOK.Store(time.Now().Unix())
	if !s.firewall && !s.soPC() {
		liberarDNS(true)
		s.firewall = true
	}
	s.abrirPortas()
	go func(fim chan struct{}) {
		t := time.NewTicker(30 * time.Second)
		defer t.Stop()
		for {
			select {
			case <-fim:
				return
			case <-t.C:
				s.mu.Lock()
				if s.fim == fim {
					s.abrirPortas()
				}
				s.mu.Unlock()
				if !s.soPC() && time.Now().Unix()-s.ultimoOK.Load() > 60 {
					m := new(dns.Msg)
					m.SetQuestion("cloudflare.com.", dns.TypeA)
					_, _ = s.perguntar(m, s.acima())
				}
			}
		}
	}(s.fim)
	registrar("DNS ligado")
}

func (s *ServidorDNS) parar() {
	s.mu.Lock()
	defer s.mu.Unlock()
	if s.fim == nil {
		return
	}
	close(s.fim)
	s.fim = nil
	for k, o := range s.ouvindo {
		o.fechar()
		delete(s.ouvindo, k)
	}
	if s.firewall {
		liberarDNS(false)
		s.firewall = false
	}
	if s.soPC() {
		if err := s.desviar(nil, false); err != nil {
			registrar("Bloqueio neste computador não saiu: %v", err)
		}
	}
	registrar("DNS desligado")
}

func (o *ouvinte) fechar() {
	_ = o.udp.Shutdown()
	_ = o.tcp.Shutdown()
}

// Chamar com mu preso. Acompanha troca de IP da máquina.
func (s *ServidorDNS) abrirPortas() {
	principal, todos := s.enderecos()
	if s.soPC() {
		principal, todos = enderecoPC, []string{enderecoPC}
	}
	for k, o := range s.ouvindo {
		if !slices.Contains(todos, k) {
			o.fechar()
			delete(s.ouvindo, k)
		}
	}
	var falha error
	for _, ip := range todos {
		if s.ouvindo[ip] != nil {
			continue
		}
		o, err := s.ouvir(net.JoinHostPort(ip, s.porta))
		if err != nil {
			if falha == nil || ip == principal {
				falha = err
			}
			continue
		}
		s.ouvindo[ip] = o
	}
	antes := s.erro
	if s.soPC() && falha == nil && antes != "" {
		return // erro do desvio continua valendo até a próxima configuração
	}
	s.erro = ""
	switch {
	case len(todos) == 0:
		s.erro = "Este computador não tem endereço de rede interna."
	case falha != nil && (len(s.ouvindo) == 0 || (principal != "" && s.ouvindo[principal] == nil)):
		s.erro = "Porta 53 ocupada por outro programa (o Windows Server com função de DNS usa esta porta)."
		if !portaOcupada(falha) {
			s.erro = cortar("Não foi possível abrir a porta 53: "+falha.Error(), 240)
		}
	}
	if s.erro != "" && s.erro != antes {
		registrar("DNS: %s", s.erro)
	}
}

func (s *ServidorDNS) ouvir(end string) (*ouvinte, error) {
	pc, err := net.ListenPacket("udp4", end)
	if err != nil {
		return nil, err
	}
	l, err := net.Listen("tcp4", end)
	if err != nil {
		pc.Close()
		return nil, err
	}
	pronto := make(chan struct{}, 2)
	n := func() { pronto <- struct{}{} }
	o := &ouvinte{
		udp: &dns.Server{PacketConn: pc, Handler: s, UDPSize: 1232, NotifyStartedFunc: n},
		tcp: &dns.Server{Listener: l, Handler: s, ReadTimeout: 5 * time.Second, WriteTimeout: 5 * time.Second, MaxTCPQueries: 64, NotifyStartedFunc: n},
	}
	go o.udp.ActivateAndServe()
	go o.tcp.ActivateAndServe()
	<-pronto
	<-pronto
	return o, nil
}

func (s *ServidorDNS) situacao() *EstadoDNS {
	r := s.regras.Load()
	if r == nil {
		return nil
	}
	s.mu.Lock()
	e := &EstadoDNS{Erro: s.erro, Versao: r.conf.Versao, Enderecos: []string{}}
	for k := range s.ouvindo {
		e.Enderecos = append(e.Enderecos, k)
	}
	s.mu.Unlock()
	slices.Sort(e.Enderecos)
	if e.Erro == "" && r.conf.Modo != "pc" && time.Now().Unix()-s.ultimoOK.Load() > 180 {
		e.Erro = "Os servidores de DNS da internet não respondem."
	}
	if e.Erro == "" && len(r.faltando) > 0 {
		e.Erro = "Listas ainda não baixadas: " + strings.Join(r.faltando, ", ") + "."
	}
	e.OK = e.Erro == ""
	e.Consultas, e.Bloqueadas, e.Falhas = s.consultas.Load(), s.bloqueadas.Load(), s.falhas.Load()
	return e
}

func (s *ServidorDNS) acima() []string {
	r := s.regras.Load()
	if r != nil && r.conf.Modo == "pc" {
		// O que está liberado segue pelo DNS que o computador já usa.
		if l := dnsDoSistema(); len(l) > 0 {
			return l
		}
	}
	if r != nil && len(r.acima) > 0 {
		return r.acima
	}
	return []string{"1.1.1.2:53", "9.9.9.9:53"}
}

func (s *ServidorDNS) ServeDNS(w dns.ResponseWriter, q *dns.Msg) {
	ip, ok := clientePermitido(w.RemoteAddr())
	if !ok {
		return
	}
	select {
	case s.vagas <- struct{}{}:
		defer func() { <-s.vagas }()
	default:
		return
	}
	if q.Response || q.Opcode != dns.OpcodeQuery || len(q.Question) != 1 || q.Question[0].Qclass != dns.ClassINET {
		m := new(dns.Msg)
		_ = w.WriteMsg(m.SetRcode(q, dns.RcodeNotImplemented))
		return
	}
	m := s.resolver(q, ip)
	m.Id, m.Question, m.Response = q.Id, q.Question, true
	m.RecursionDesired, m.RecursionAvailable = q.RecursionDesired, true
	// OPT é de cada conexão: troca o de cima pelo nosso.
	m.Extra = slices.DeleteFunc(m.Extra, func(x dns.RR) bool { return x.Header().Rrtype == dns.TypeOPT })
	tam := dns.MinMsgSize
	if o := q.IsEdns0(); o != nil {
		m.SetEdns0(1232, o.Do())
		tam = int(min(1232, max(dns.MinMsgSize, o.UDPSize())))
	}
	if _, tcp := w.RemoteAddr().(*net.TCPAddr); tcp {
		tam = dns.MaxMsgSize
	}
	m.Truncate(tam)
	_ = w.WriteMsg(m)
}

func resposta(q *dns.Msg, rcode int) *dns.Msg {
	m := new(dns.Msg)
	m.SetRcode(q, rcode)
	if rcode == dns.RcodeNameError {
		// O SOA diz por quanto tempo guardar o "não existe": pouco, para liberar rápido.
		m.Ns = []dns.RR{&dns.SOA{Hdr: dns.RR_Header{Name: q.Question[0].Name, Rrtype: dns.TypeSOA, Class: dns.ClassINET, Ttl: 30}, Ns: "bloqueado.", Mbox: "bloqueado.", Serial: 1, Refresh: 3600, Retry: 600, Expire: 86400, Minttl: 30}}
	}
	return m
}

func (s *ServidorDNS) resolver(q *dns.Msg, ip netip.Addr) *dns.Msg {
	s.consultas.Add(1)
	p := q.Question[0]
	nome := strings.ToLower(strings.TrimSuffix(p.Name, "."))
	r := s.regras.Load()
	if r == nil {
		return resposta(q, dns.RcodeServerFailure)
	}
	if srv := r.interno(nome); srv != "" {
		m, err := s.trocar(q, srv)
		if err != nil {
			s.falhas.Add(1)
			return resposta(q, dns.RcodeServerFailure)
		}
		return m
	}
	// Nomes da rede local não vazam para a internet.
	if !strings.Contains(nome, ".") && p.Qtype != dns.TypeNS && p.Qtype != dns.TypeDS && p.Qtype != dns.TypeDNSKEY || strings.HasSuffix(nome, ".local") || reversoPrivado(nome) {
		return resposta(q, dns.RcodeNameError)
	}
	g := r.grupo(ip)
	bloqueia, cat := false, ""
	if !s.repassar.Load() && nome != s.painel {
		bloqueia, cat = r.decidir(g, nome, time.Now())
	}
	if bloqueia {
		s.bloqueadas.Add(1)
		if p.Qtype == dns.TypeA && cat != semRegistro {
			s.anotar(g, ip, nome, cat)
		}
		return resposta(q, dns.RcodeNameError)
	}
	m, filtrado, err := s.buscar(q)
	if err != nil {
		s.falhas.Add(1)
		return resposta(q, dns.RcodeServerFailure)
	}
	if p.Qtype == dns.TypeA && !s.repassar.Load() {
		if filtrado && g != nil && (g.permitidos.tem(nome) || !slices.Contains(g.conf.Categorias, "perigosos")) {
			// Liberado no painel: pergunta a quem não filtra.
			if x, err := s.trocar(q, "1.1.1.1:53"); err == nil {
				m, filtrado = x, false
			}
		}
		if filtrado {
			s.bloqueadas.Add(1)
			s.anotar(g, ip, nome, "perigosos")
		} else if m.Rcode == dns.RcodeSuccess && nome != s.painel {
			s.anotar(g, ip, nome, "")
		}
	}
	return m
}

func (s *ServidorDNS) buscar(q *dns.Msg) (*dns.Msg, bool, error) {
	k := chaveCache(q)
	m, vencida := s.cache.ler(k)
	if m == nil || vencida {
		n, err := s.perguntar(q, s.acima())
		switch {
		case err == nil:
			s.cache.gravar(k, n)
			m = n.Copy()
		case m == nil:
			return nil, false, err
		}
		// Sem internet: a resposta vencida é melhor que nenhuma.
	}
	return m, zerado(m), nil
}

// O 1.1.1.2 responde 0.0.0.0 para sites perigosos.
func zerado(m *dns.Msg) bool {
	for _, x := range m.Answer {
		if a, ok := x.(*dns.A); ok && a.A.IsUnspecified() {
			return true
		}
	}
	return false
}

func (s *ServidorDNS) perguntar(q *dns.Msg, acima []string) (*dns.Msg, error) {
	err := errors.New("sem servidor de DNS")
	for _, srv := range acima {
		var m *dns.Msg
		if m, err = s.trocar(q, srv); err == nil && m.Rcode != dns.RcodeServerFailure && m.Rcode != dns.RcodeRefused {
			s.ultimoOK.Store(time.Now().Unix())
			return m, nil
		} else if err == nil {
			// Domínio com defeito também responde assim: o servidor está vivo.
			s.ultimoOK.Store(time.Now().Unix())
			err = fmt.Errorf("resposta %s", dns.RcodeToString[m.Rcode])
		}
	}
	return nil, err
}

func (s *ServidorDNS) trocar(q *dns.Msg, srv string) (*dns.Msg, error) {
	n := new(dns.Msg)
	n.SetQuestion(q.Question[0].Name, q.Question[0].Qtype)
	n.CheckingDisabled = q.CheckingDisabled
	o := q.IsEdns0()
	n.SetEdns0(1232, o != nil && o.Do())
	c := &dns.Client{Net: "udp", Timeout: 1500 * time.Millisecond, UDPSize: 1232}
	m, _, err := c.Exchange(n, srv)
	if err == nil && m.Truncated {
		c.Net, c.Timeout = "tcp", 3*time.Second
		m, _, err = c.Exchange(n, srv)
	}
	if err == nil && (len(m.Question) != 1 || !strings.EqualFold(m.Question[0].Name, n.Question[0].Name) || m.Question[0].Qtype != n.Question[0].Qtype) {
		return nil, errors.New("resposta não corresponde à pergunta")
	}
	return m, err
}

type itemCache struct {
	m      *dns.Msg
	em     time.Time
	limite time.Duration
}

type cacheDNS struct {
	mu sync.Mutex
	m  map[string]itemCache
}

const (
	maxCache    = 20000
	guardaVelha = 24 * time.Hour
)

func chaveCache(q *dns.Msg) string {
	o := q.IsEdns0()
	return fmt.Sprintf("%s|%d|%t|%t", strings.ToLower(q.Question[0].Name), q.Question[0].Qtype, o != nil && o.Do(), q.CheckingDisabled)
}

func (c *cacheDNS) ler(k string) (*dns.Msg, bool) {
	c.mu.Lock()
	i, ok := c.m[k]
	c.mu.Unlock()
	if !ok {
		return nil, false
	}
	idade := time.Since(i.em)
	if idade > i.limite+guardaVelha {
		return nil, false
	}
	m := i.m.Copy()
	for _, l := range [][]dns.RR{m.Answer, m.Ns, m.Extra} {
		for _, x := range l {
			if h := x.Header(); h.Rrtype != dns.TypeOPT {
				h.Ttl = uint32(max(5, int64(h.Ttl)-int64(idade.Seconds())))
			}
		}
	}
	return m, idade > i.limite
}

func (c *cacheDNS) gravar(k string, m *dns.Msg) {
	ttl := uint32(3600)
	n := 0
	for _, x := range m.Answer {
		ttl, n = min(ttl, x.Header().Ttl), n+1
	}
	if n == 0 {
		ttl = 30
		for _, x := range m.Ns {
			if a, ok := x.(*dns.SOA); ok {
				ttl = min(a.Minttl, a.Hdr.Ttl, 300)
			}
		}
	}
	c.mu.Lock()
	defer c.mu.Unlock()
	if c.m == nil {
		c.m = map[string]itemCache{}
	}
	if len(c.m) >= maxCache {
		// A ordem do mapa é aleatória: descarta um décimo qualquer.
		tirar := maxCache / 10
		for x := range c.m {
			delete(c.m, x)
			if tirar--; tirar <= 0 {
				break
			}
		}
	}
	c.m[k] = itemCache{m.Copy(), time.Now(), time.Duration(max(5, ttl)) * time.Second}
}
