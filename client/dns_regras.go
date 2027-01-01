package main

import (
	"bufio"
	"compress/gzip"
	"crypto/sha256"
	"encoding/hex"
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"net"
	"net/http"
	"net/netip"
	"os"
	"path/filepath"
	"slices"
	"strings"
	"sync"
	"time"

	"golang.org/x/net/publicsuffix"
)

type CategoriaDNS struct {
	Dominios []string `json:"dominios"`
	Lista    string   `json:"lista"` // SHA-256 da lista grande, ou vazio
}

type JanelaDNS struct {
	Dias       []int    `json:"dias"` // 0 = domingo
	De         string   `json:"de"`
	Ate        string   `json:"ate"`
	Categorias []string `json:"categorias"`
}

type GrupoDNS struct {
	ID         int        `json:"id"`
	Faixas     []string   `json:"faixas"` // vazio = todos os demais
	Categorias []string   `json:"categorias"`
	Livre      *JanelaDNS `json:"livre"`
	Bloqueados []string   `json:"bloqueados"`
	Permitidos []string   `json:"permitidos"`
	Registro   string     `json:"registro"` // nenhum, bloqueios ou tudo
}

type InternoDNS struct {
	Dominio  string `json:"dominio"`
	Servidor string `json:"servidor"`
}

type ConfDNS struct {
	Versao     string                  `json:"versao"`
	Modo       string                  `json:"modo"`    // vazio = atende a rede; "pc" = só este computador
	SemDoH     bool                    `json:"sem_doh"` // desliga o DNS próprio dos navegadores
	Acima      []string                `json:"acima"`
	Internos   []InternoDNS            `json:"internos"`
	Grupos     []GrupoDNS              `json:"grupos"`
	Categorias map[string]CategoriaDNS `json:"categorias"`
}

type RefDNS struct {
	Versao string `json:"versao"`
}

const semRegistro = "-"

// Conjunto de domínios guardado como números: 1 milhão de sites ocupa 8 MB.
type conjunto []uint64

func soma(s string) uint64 {
	h := uint64(14695981039346656037)
	for i := 0; i < len(s); i++ {
		h = (h ^ uint64(s[i])) * 1099511628211
	}
	return h
}

func novoConjunto(l []string) conjunto {
	c := make(conjunto, 0, len(l))
	for _, x := range l {
		c = append(c, soma(x))
	}
	slices.Sort(c)
	return slices.Compact(c)
}

// Vale para o domínio e tudo abaixo dele.
func (c conjunto) tem(nome string) bool {
	for len(c) > 0 {
		if _, ok := slices.BinarySearch(c, soma(nome)); ok {
			return true
		}
		i := strings.IndexByte(nome, '.')
		if i < 0 {
			break
		}
		nome = nome[i+1:]
	}
	return false
}

type grupoPronto struct {
	conf                   GrupoDNS
	faixas                 []netip.Prefix
	bloqueados, permitidos conjunto
	de, ate                int
}

type regrasDNS struct {
	conf     ConfDNS
	acima    []string
	grupos   []grupoPronto
	cats     map[string][]conjunto
	faltando []string
}

func minutos(s string) int {
	t, err := time.Parse("15:04", s)
	if err != nil {
		return -1
	}
	return t.Hour()*60 + t.Minute()
}

func montarRegras(c ConfDNS, pasta string) *regrasDNS {
	r := &regrasDNS{conf: c, cats: map[string][]conjunto{}}
	for _, a := range c.Acima {
		if ip, err := netip.ParseAddr(a); err == nil {
			r.acima = append(r.acima, net.JoinHostPort(ip.String(), "53"))
		}
	}
	for _, g := range c.Grupos {
		p := grupoPronto{conf: g, bloqueados: novoConjunto(g.Bloqueados), permitidos: novoConjunto(g.Permitidos), de: -1, ate: -1}
		for _, f := range g.Faixas {
			if x, err := netip.ParsePrefix(f); err == nil {
				p.faixas = append(p.faixas, x.Masked())
			} else if a, err := netip.ParseAddr(f); err == nil {
				p.faixas = append(p.faixas, netip.PrefixFrom(a, a.BitLen()))
			}
		}
		// Faixa ilegível não pode virar "todos".
		if len(g.Faixas) > 0 && len(p.faixas) == 0 {
			continue
		}
		if g.Livre != nil {
			p.de, p.ate = minutos(g.Livre.De), minutos(g.Livre.Ate)
		}
		r.grupos = append(r.grupos, p)
	}
	for nome, x := range c.Categorias {
		l := []conjunto{novoConjunto(x.Dominios)}
		if x.Lista != "" {
			if g, err := lerLista(pasta, x.Lista); err == nil {
				l = append(l, g)
			} else {
				r.faltando = append(r.faltando, nome)
			}
		}
		r.cats[nome] = l
	}
	slices.Sort(r.faltando)
	return r
}

func (r *regrasDNS) interno(nome string) string {
	if len(r.conf.Internos) == 0 {
		return ""
	}
	for _, i := range r.conf.Internos {
		if nome == i.Dominio || strings.HasSuffix(nome, "."+i.Dominio) {
			return net.JoinHostPort(i.Servidor, "53")
		}
	}
	if reversoPrivado(nome) {
		return net.JoinHostPort(r.conf.Internos[0].Servidor, "53")
	}
	return ""
}

func reversoPrivado(nome string) bool {
	p, ok := strings.CutSuffix(nome, ".in-addr.arpa")
	if !ok {
		return false
	}
	x := strings.Split(p, ".")
	slices.Reverse(x)
	for len(x) < 4 {
		x = append(x, "0")
	}
	a, err := netip.ParseAddr(strings.Join(x, "."))
	return err == nil && (a.IsPrivate() || a.IsLoopback() || a.IsLinkLocalUnicast())
}

// Vence a faixa mais específica; o grupo sem faixa recebe os demais.
func (r *regrasDNS) grupo(ip netip.Addr) *grupoPronto {
	var geral, melhor *grupoPronto
	bits := -1
	for i := range r.grupos {
		g := &r.grupos[i]
		if len(g.faixas) == 0 && geral == nil {
			geral = g
		}
		for _, f := range g.faixas {
			if f.Contains(ip) && f.Bits() > bits {
				melhor, bits = g, f.Bits()
			}
		}
	}
	if melhor != nil {
		return melhor
	}
	return geral
}

func (g *grupoPronto) livre(cat string, agora time.Time) bool {
	l := g.conf.Livre
	if l == nil || g.de < 0 || g.ate < 0 || !slices.Contains(l.Categorias, cat) {
		return false
	}
	m, dia := agora.Hour()*60+agora.Minute(), int(agora.Weekday())
	if g.de < g.ate {
		return slices.Contains(l.Dias, dia) && m >= g.de && m < g.ate
	}
	// Passa da meia-noite: a madrugada pertence ao dia anterior.
	return slices.Contains(l.Dias, dia) && m >= g.de || slices.Contains(l.Dias, (dia+6)%7) && m < g.ate
}

// Avisos que mandam o navegador e o iPhone não usarem um DNS próprio.
var sinaisDoH = novoConjunto([]string{"use-application-dns.net", "mask.icloud.com", "mask-h2.icloud.com"})

func (r *regrasDNS) decidir(g *grupoPronto, nome string, agora time.Time) (bool, string) {
	if g == nil || g.permitidos.tem(nome) {
		return false, ""
	}
	if g.bloqueados.tem(nome) {
		return true, "proprios"
	}
	if (len(g.conf.Categorias) > 0 || len(g.bloqueados) > 0) && sinaisDoH.tem(nome) {
		return true, semRegistro
	}
	for _, c := range g.conf.Categorias {
		if g.livre(c, agora) {
			continue
		}
		for _, l := range r.cats[c] {
			if l.tem(nome) {
				return true, c
			}
		}
	}
	return false, ""
}

// ---- registro de acessos, somado por hora

type chaveReg struct {
	hora             int64
	ip, dominio, cat string
}

type ItemReg struct {
	Hora      int64  `json:"hora"`
	IP        string `json:"ip"`
	Dominio   string `json:"dominio"`
	Categoria string `json:"categoria"`
	N         int    `json:"n"`
}

func siteBase(nome string) string {
	// bet.br é das casas de aposta autorizadas e ainda falta na lista pública de terminações.
	if p, ok := strings.CutSuffix(nome, ".bet.br"); ok {
		return p[strings.LastIndexByte(p, '.')+1:] + ".bet.br"
	}
	if d, err := publicsuffix.EffectiveTLDPlusOne(nome); err == nil {
		return d
	}
	return nome
}

type registroDNS struct {
	mu sync.Mutex
	m  map[chaveReg]int
}

const maxRegistros = 50000

func (s *ServidorDNS) anotar(g *grupoPronto, ip netip.Addr, nome, cat string) {
	if g == nil || g.conf.Registro != "tudo" && (g.conf.Registro != "bloqueios" || cat == "") {
		return
	}
	// Guarda só o site (youtube.com), não cada endereço usado por ele.
	d := siteBase(nome)
	k := chaveReg{time.Now().Truncate(time.Hour).Unix(), ip.String(), cortar(d, 190), cat}
	s.reg.mu.Lock()
	defer s.reg.mu.Unlock()
	if s.reg.m == nil {
		s.reg.m = map[chaveReg]int{}
	}
	if _, ok := s.reg.m[k]; ok || len(s.reg.m) < maxRegistros {
		s.reg.m[k]++
	}
}

func (r *registroDNS) tirar(n int) []ItemReg {
	r.mu.Lock()
	defer r.mu.Unlock()
	l := []ItemReg{}
	for k, q := range r.m {
		if len(l) >= n {
			break
		}
		l = append(l, ItemReg{k.hora, k.ip, k.dominio, k.cat, q})
		delete(r.m, k)
	}
	return l
}

func (r *registroDNS) devolver(l []ItemReg) {
	r.mu.Lock()
	defer r.mu.Unlock()
	if r.m == nil {
		r.m = map[chaveReg]int{}
	}
	for _, x := range l {
		r.m[chaveReg{x.Hora, x.IP, x.Dominio, x.Categoria}] += x.N
	}
}

func (s *ServidorDNS) enviarRegistros(c *Config) {
	for range 5 {
		l := s.reg.tirar(2000)
		if len(l) == 0 {
			return
		}
		if err := enviar(c.Servidor, c.Token, "dns/registros", map[string]any{"itens": l}, nil); err != nil {
			s.reg.devolver(l)
			registrar("Registros de sites não enviados: %v", err)
			return
		}
	}
}

// ---- configuração e listas em disco

func (s *ServidorDNS) aplicar(c ConfDNS) {
	r := montarRegras(c, pastaDNS())
	if a := s.regras.Load(); a != nil && a.conf.Modo != c.Modo {
		s.parar()
	}
	s.regras.Store(r)
	s.iniciar()
	s.mu.Lock()
	defer s.mu.Unlock()
	if c.Modo == "pc" && s.erro == "" {
		if err := s.desviar(r.desviados(), c.SemDoH); err != nil {
			s.erro = cortar(err.Error(), 240)
			registrar("Bloqueio neste computador: %s", s.erro)
		}
	}
}

// Sites que o Windows vai perguntar a nós. Os outros seguem pelo DNS de sempre:
// se o app parar, a internet continua.
func (r *regrasDNS) desviados() []string {
	var l []string
	for _, g := range r.conf.Grupos {
		l = append(l, g.Bloqueados...)
		for _, c := range g.Categorias {
			l = append(l, r.conf.Categorias[c].Dominios...)
		}
	}
	if len(l) == 0 {
		return nil
	}
	l = append(l, "use-application-dns.net", "mask.icloud.com", "mask-h2.icloud.com")
	slices.Sort(l)
	return slices.Compact(l)
}

// Liga com a última configuração, antes de falar com o painel.
func (s *ServidorDNS) carregar() {
	b, err := os.ReadFile(filepath.Join(pastaDNS(), "config.json"))
	var c ConfDNS
	if err == nil && json.Unmarshal(b, &c) == nil && c.Versao != "" {
		s.aplicar(c)
	}
}

// Compara com o que o painel pediu. Roda em segundo plano porque baixar listas demora.
func (s *ServidorDNS) ajustar(c *Config, ref *RefDNS) {
	if !s.baixando.CompareAndSwap(false, true) {
		return
	}
	go func() {
		defer s.baixando.Store(false)
		if err := s.atualizar(c, ref); err != nil {
			registrar("DNS: %v", err)
		}
	}()
}

func (s *ServidorDNS) atualizar(c *Config, ref *RefDNS) error {
	r := s.regras.Load()
	if ref == nil {
		if r != nil {
			s.parar()
			s.regras.Store(nil)
			return os.RemoveAll(pastaDNS())
		}
		return nil
	}
	if r != nil && r.conf.Versao == ref.Versao && len(r.faltando) == 0 {
		return nil
	}
	var n ConfDNS
	if r != nil && r.conf.Versao == ref.Versao {
		n = r.conf
	} else if err := enviar(c.Servidor, c.Token, "dns/config", map[string]any{}, &n); err != nil {
		return err
	}
	if n.Versao == "" || len(n.Grupos) == 0 {
		return errors.New("configuração recebida incompleta")
	}
	if err := prepararPasta(pastaDNS()); err != nil {
		return err
	}
	var falha error
	usadas := map[string]bool{"config.json": true}
	for nome, x := range n.Categorias {
		if x.Lista == "" {
			continue
		}
		usadas[x.Lista+".gz"] = true
		if _, err := os.Stat(arquivoLista(pastaDNS(), x.Lista)); err == nil && (r == nil || !slices.Contains(r.faltando, nome)) {
			continue
		}
		if err := baixarLista(c, nome, x.Lista); err != nil {
			falha = fmt.Errorf("lista %s: %w", nome, err)
			// Fica com a lista anterior em vez de abrir tudo.
			if r != nil {
				if v := r.conf.Categorias[nome].Lista; v != "" {
					usadas[v+".gz"] = true
				}
			}
		}
	}
	if falha != nil && r != nil {
		return falha
	}
	b, _ := json.Marshal(n)
	arq := filepath.Join(pastaDNS(), "config.json")
	if err := os.WriteFile(arq+".tmp", b, 0o600); err != nil {
		return err
	}
	if err := os.Rename(arq+".tmp", arq); err != nil {
		return err
	}
	s.aplicar(n)
	if l, err := os.ReadDir(pastaDNS()); err == nil {
		for _, e := range l {
			if !usadas[e.Name()] {
				_ = os.Remove(filepath.Join(pastaDNS(), e.Name()))
			}
		}
	}
	return falha
}

func arquivoLista(pasta, hash string) string { return filepath.Join(pasta, hash+".gz") }

const maxLista = 60 << 20

func hashValido(h string) bool {
	b, err := hex.DecodeString(h)
	return err == nil && len(b) == 32
}

func baixarLista(c *Config, nome, hash string) error {
	if !hashValido(hash) {
		return errors.New("identificação inválida")
	}
	req, err := http.NewRequest("GET", c.Servidor+"/api/v1/dns/listas/"+hash, nil)
	if err != nil {
		return err
	}
	req.Header.Set("Authorization", "Bearer "+c.Token)
	req.Header.Set("User-Agent", "SJCyber/"+versao)
	cl := *clienteHTTP
	cl.Timeout = 10 * time.Minute
	r, err := cl.Do(req)
	if err != nil {
		return err
	}
	defer r.Body.Close()
	if r.StatusCode != 200 {
		return fmt.Errorf("resposta %d do painel", r.StatusCode)
	}
	arq := arquivoLista(pastaDNS(), hash)
	f, err := os.OpenFile(arq+".tmp", os.O_CREATE|os.O_TRUNC|os.O_WRONLY, 0o600)
	if err != nil {
		return err
	}
	h := sha256.New()
	n, err := io.Copy(io.MultiWriter(f, h), io.LimitReader(r.Body, maxLista+1))
	if e := f.Close(); err == nil {
		err = e
	}
	if err == nil && n > maxLista {
		err = errors.New("arquivo grande demais")
	}
	if err == nil && hex.EncodeToString(h.Sum(nil)) != hash {
		err = errors.New("arquivo não confere")
	}
	if err != nil {
		_ = os.Remove(arq + ".tmp")
		return err
	}
	return os.Rename(arq+".tmp", arq)
}

func lerLista(pasta, hash string) (conjunto, error) {
	if !hashValido(hash) {
		return nil, errors.New("identificação inválida")
	}
	f, err := os.Open(arquivoLista(pasta, hash))
	if err != nil {
		return nil, err
	}
	defer f.Close()
	z, err := gzip.NewReader(f)
	if err != nil {
		return nil, err
	}
	var c conjunto
	e := bufio.NewScanner(io.LimitReader(z, 400<<20))
	for e.Scan() {
		if t := e.Text(); t != "" && len(c) < 5_000_000 {
			c = append(c, soma(t))
		}
	}
	if err := e.Err(); err != nil {
		return nil, err
	}
	slices.Sort(c)
	return slices.Clip(slices.Compact(c)), nil
}
