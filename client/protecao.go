package main

import (
	"archive/zip"
	"bytes"
	"context"
	"crypto/sha256"
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"net"
	"net/netip"
	"net/url"
	"os"
	"path/filepath"
	"regexp"
	"slices"
	"strconv"
	"strings"
	"sync"
	"time"
)

// Proteção com volta: isola a máquina ou bloqueia um IP, e desfaz quando o painel mandar.
// O painel diz o estado desejado a cada contato; o app só faz o que muda.

type ConfProtecao struct {
	Ransomware string   `json:"ransomware"` // "avisar" ou "isolar"
	Desligar   bool     `json:"desligar"`   // desliga se a criptografia continuar depois de isolar
	Isolar     bool     `json:"isolar"`
	Bloqueios  []string `json:"bloqueios"`
	Pastas     []string `json:"pastas"`
}

type EstadoProtecao struct {
	Isolada   bool       `json:"isolada"`
	Motivo    string     `json:"motivo,omitempty"`
	Local     bool       `json:"local,omitempty"`    // o próprio app isolou e o painel ainda não sabe
	Liberada  bool       `json:"liberada,omitempty"` // alguém liberou no computador
	Bloqueios []string   `json:"bloqueios"`
	Erro      string     `json:"erro,omitempty"`
	Pastas    int        `json:"pastas"`
	Fraquezas []Fraqueza `json:"fraquezas,omitempty"`
}

// Configuração fraca do sistema, com correção que dá para desfazer.
type Fraqueza struct {
	Codigo string `json:"codigo"`
	Fraco  bool   `json:"fraco"`
}

type guardado struct {
	Conf      ConfProtecao `json:"conf"`
	Isolada   bool         `json:"isolada"`
	Motivo    string       `json:"motivo"`
	Local     bool         `json:"local"`
	Bloqueios []string     `json:"bloqueios"`
	Desligou  string       `json:"desligou,omitempty"` // motivo; só desliga uma vez por isolamento
}

type Protecao struct {
	mu       sync.Mutex
	g        guardado
	ligada   bool
	liberada bool
	erro     string
	erroBloq string
	eventos  []Evento
	painel   string
	acorda   chan struct{}
	vigia    *vigia
	parar    context.CancelFunc
	rodando  sync.WaitGroup
	atento   time.Time // a partir daqui, sinal novo significa que isolar não bastou

	// Trocados nos testes.
	isolar   func(ips []netip.Addr, porta int) error
	liberar  func() error
	bloquear func([]string) error
	desligar func(motivo string) error
}

func novaProtecao(painel string) *Protecao {
	return &Protecao{painel: painel, acorda: make(chan struct{}, 1), isolar: isolarRede, liberar: liberarRede, bloquear: bloquearIPs, desligar: desligarMaquina}
}

func arquivoProtecao() string { return filepath.Join(pastaProtecao(), "protecao.json") }
func pedidoLiberar() string   { return filepath.Join(pastaProtecao(), "liberar.pedido") }

// Chamar com mu preso.
func (p *Protecao) gravar() {
	b, _ := json.Marshal(p.g)
	if err := prepararPasta(pastaProtecao()); err == nil {
		if err = os.WriteFile(arquivoProtecao()+".tmp", b, 0o600); err == nil {
			_ = os.Rename(arquivoProtecao()+".tmp", arquivoProtecao())
		}
	}
}

// Depois de reiniciar, a máquina isolada continua isolada até alguém decidir.
func (p *Protecao) carregar() {
	b, err := os.ReadFile(arquivoProtecao())
	if err != nil || json.Unmarshal(b, &p.g) != nil {
		return
	}
	p.mu.Lock()
	p.ligada = true
	if p.g.Isolada {
		p.aplicarIsolamento()
	}
	if p.g.Desligou != "" {
		p.eventos = append(p.eventos, Evento{Tipo: "ransomware_desligou", Detalhe: cortar("ligado de novo e ainda isolado. Motivo: "+p.g.Desligou, 240), Quantidade: 1})
	}
	if len(p.g.Bloqueios) > 0 {
		_ = p.bloquear(p.g.Bloqueios)
	}
	c := p.g.Conf
	p.mu.Unlock()
	p.vigiar(c)
}

func (p *Protecao) encerrar() {
	p.mu.Lock()
	if p.parar != nil {
		p.parar()
		p.parar = nil
	}
	p.mu.Unlock()
	p.rodando.Wait()
}

func (p *Protecao) avisarJa() {
	select {
	case p.acorda <- struct{}{}:
	default:
	}
}

func enderecosPainel(s string) ([]netip.Addr, int) {
	u, err := url.Parse(s)
	if err != nil {
		return nil, 0
	}
	porta, _ := strconv.Atoi(u.Port())
	if porta == 0 {
		porta = 443
		if u.Scheme == "http" {
			porta = 80
		}
	}
	var r []netip.Addr
	ctx, fim := context.WithTimeout(context.Background(), 5*time.Second)
	defer fim()
	l, _ := net.DefaultResolver.LookupNetIP(ctx, "ip", u.Hostname())
	for _, a := range l {
		r = append(r, a.Unmap())
	}
	return r, porta
}

// Chamar com mu preso.
func (p *Protecao) aplicarIsolamento() {
	ips, porta := enderecosPainel(p.painel)
	p.erro = ""
	if len(ips) == 0 {
		// Sem saber o endereço do painel, isolar tiraria a única forma de voltar à distância.
		p.erro = "Não isolou: o endereço do painel não foi encontrado."
	} else if err := p.isolar(ips, porta); err != nil {
		p.erro = cortar("Não isolou: "+err.Error(), 240)
	}
	p.g.Isolada = p.erro == ""
	if p.erro != "" {
		registrar("Proteção: %s", p.erro)
	}
}

// ransomware é chamado pelo vigia, sem esperar o painel: cada segundo conta.
func (p *Protecao) ransomware(motivo string) {
	p.mu.Lock()
	motivo = cortar(motivo, 200)
	registrar("Sinal de ransomware: %s", motivo)
	p.eventos = append(p.eventos, Evento{Tipo: "ransomware", Detalhe: motivo, Quantidade: 1})
	if p.g.Conf.Ransomware == "isolar" && !p.g.Isolada {
		p.g.Motivo = motivo
		p.aplicarIsolamento()
		p.g.Local = p.g.Isolada
		if p.g.Isolada {
			registrar("Máquina isolada da rede")
		}
	}
	// Vale também quando isolar falhou: aí é ainda mais importante parar.
	if p.g.Conf.Ransomware == "isolar" && p.g.Conf.Desligar && p.g.Desligou == "" {
		p.atento = time.Now().Add(esperaAposIsolar)
		if p.vigia != nil {
			p.vigia.armar(p.atento)
		}
	}
	p.gravar()
	p.mu.Unlock()
	p.avisarJa()
}

// Chamar com mu preso.
func (p *Protecao) desarmar() {
	p.atento = time.Time{}
	if p.vigia != nil {
		p.vigia.armar(time.Time{})
	}
}

// continua é chamado quando surge sinal novo depois do isolamento: o vírus está nesta máquina.
func (p *Protecao) continua(motivo string) {
	p.mu.Lock()
	defer p.avisarJa()
	defer p.mu.Unlock()
	if p.g.Conf.Ransomware != "isolar" || !p.g.Conf.Desligar || p.g.Desligou != "" {
		return
	}
	motivo = cortar(motivo, 180)
	registrar("A criptografia continuou, desligando: %s", motivo)
	// Grava antes: ao ligar de novo, não entra em ciclo de desligamento.
	p.g.Desligou = motivo
	p.gravar()
	if err := p.desligar(motivo); err != nil {
		p.g.Desligou = ""
		p.erro = cortar("Não desligou: "+err.Error(), 240)
		registrar("Proteção: %s", p.erro)
		p.atento = time.Now().Add(esperaAposIsolar)
		if p.vigia != nil {
			p.vigia.armar(p.atento)
		}
		p.gravar()
		return
	}
	p.atento = time.Time{}
	p.eventos = append(p.eventos, Evento{Tipo: "ransomware_desligou", Detalhe: motivo, Quantidade: 1})
}

func (p *Protecao) tirarEventos() []Evento {
	p.mu.Lock()
	defer p.mu.Unlock()
	l := p.eventos
	p.eventos = nil
	return l
}

func (p *Protecao) situacao(fr []Fraqueza) *EstadoProtecao {
	p.mu.Lock()
	defer p.mu.Unlock()
	if !p.ligada {
		return nil
	}
	e := &EstadoProtecao{Isolada: p.g.Isolada, Motivo: p.g.Motivo, Local: p.g.Local, Liberada: p.liberada, Bloqueios: append([]string{}, p.g.Bloqueios...), Erro: p.erro, Fraquezas: fr}
	if e.Erro == "" {
		e.Erro = p.erroBloq
	}
	if p.vigia != nil {
		e.Pastas = p.vigia.pastas()
	}
	return e
}

// ajustar compara com o pedido do painel. "enviado" é o estado que foi nesta conversa:
// se a máquina se isolou depois disso, o painel ainda não sabe e a resposta dele não vale para isso.
func (p *Protecao) ajustar(c *ConfProtecao, enviado *EstadoProtecao) {
	p.mu.Lock()
	if c == nil {
		if p.ligada {
			if p.g.Isolada {
				_ = p.liberar()
			}
			_ = p.bloquear(nil)
			p.g, p.ligada, p.erro, p.erroBloq, p.liberada = guardado{}, false, "", "", false
			_ = os.Remove(arquivoProtecao())
			p.mu.Unlock()
			p.vigiar(ConfProtecao{})
			return
		}
		p.mu.Unlock()
		return
	}
	primeira := !p.ligada
	p.ligada = true
	mudou := primeira || !slices.Equal(p.g.Conf.Pastas, c.Pastas) || p.g.Conf.Ransomware != c.Ransomware
	p.g.Conf = *c
	if enviado != nil && enviado.Liberada {
		p.liberada = false
	}
	switch {
	case c.Isolar && !p.g.Isolada && !p.liberada:
		p.g.Motivo = "Pedido do painel"
		p.aplicarIsolamento()
		p.g.Local = false
	case !c.Isolar && p.g.Isolada && enviado != nil && enviado.Isolada:
		if err := p.liberar(); err != nil {
			p.erro = cortar("Não voltou ao normal: "+err.Error(), 240)
		} else {
			p.g.Isolada, p.g.Local, p.g.Motivo, p.g.Desligou, p.erro = false, false, "", "", ""
			p.desarmar()
			registrar("Isolamento desfeito")
		}
	case c.Isolar && p.g.Isolada:
		p.g.Local = false
	}
	quer := []string{}
	proibidos := enderecosIntocaveis(p.painel)
	p.erroBloq = ""
	for _, t := range c.Bloqueios {
		a, err := netip.ParseAddr(t)
		if err != nil || a.IsLoopback() || a.IsUnspecified() || a.IsMulticast() || slices.Contains(proibidos, a.Unmap()) {
			p.erroBloq = "Não bloqueou " + cortar(t, 45) + ": é o roteador, o DNS, o painel ou esta máquina."
			continue
		}
		quer = append(quer, a.Unmap().String())
	}
	slices.Sort(quer)
	quer = slices.Compact(quer)
	if !slices.Equal(quer, p.g.Bloqueios) {
		if err := p.bloquear(quer); err != nil {
			p.erroBloq = cortar("Bloqueio de IP não aplicado: "+err.Error(), 240)
		} else {
			p.g.Bloqueios = quer
		}
	}
	p.gravar()
	p.mu.Unlock()
	if mudou {
		p.vigiar(*c)
	}
}

func enderecosIntocaveis(painel string) []netip.Addr {
	l, _ := enderecosPainel(painel)
	for _, r := range redes() {
		for _, t := range r.IPs {
			if a, err := netip.ParseAddr(t); err == nil {
				l = append(l, a)
			}
		}
	}
	return append(l, roteadoresEDNS()...)
}

// tique roda a cada poucos segundos: pedido de liberação feito no próprio computador.
func (p *Protecao) tique() {
	if _, err := os.Stat(pedidoLiberar()); err != nil {
		return
	}
	_ = os.Remove(pedidoLiberar())
	p.mu.Lock()
	if p.g.Isolada {
		if err := p.liberar(); err == nil {
			p.g.Isolada, p.g.Local, p.g.Motivo, p.g.Desligou, p.liberada = false, false, "", "", true
			p.desarmar()
			p.gravar()
			registrar("Isolamento desfeito neste computador")
		}
	}
	p.mu.Unlock()
	p.avisarJa()
}

// Saída de emergência, para o administrador na frente da máquina.
func liberarLocal() error {
	if err := prepararPasta(pastaProtecao()); err != nil {
		return err
	}
	if err := os.WriteFile(pedidoLiberar(), nil, 0o600); err != nil {
		return fmt.Errorf("execute como administrador: %w", err)
	}
	time.Sleep(8 * time.Second)
	if _, err := os.Stat(pedidoLiberar()); err == nil {
		// Serviço parado: faz direto.
		_ = os.Remove(pedidoLiberar())
		if err := liberarRede(); err != nil {
			return err
		}
		var g guardado
		if b, err := os.ReadFile(arquivoProtecao()); err == nil && json.Unmarshal(b, &g) == nil {
			g.Isolada, g.Local, g.Desligou = false, false, ""
			b, _ = json.Marshal(g)
			_ = os.WriteFile(arquivoProtecao(), b, 0o600)
		}
	}
	fmt.Println("A máquina voltou para a rede.")
	return nil
}

// Desinstalação: nada pode ficar para trás.
func limparProtecao() {
	var g guardado
	if b, err := os.ReadFile(arquivoProtecao()); err == nil {
		_ = json.Unmarshal(b, &g)
	}
	_ = liberarRede()
	_ = bloquearIPs(nil)
	for _, d := range pastasIscas(g.Conf.Pastas) {
		apagarIscas(d)
	}
	_ = os.RemoveAll(pastaProtecao())
}

// ---- vigia de ransomware

func (p *Protecao) vigiar(c ConfProtecao) {
	p.mu.Lock()
	defer p.mu.Unlock()
	if p.parar != nil {
		p.parar()
		p.parar = nil
	}
	if p.vigia != nil {
		for d := range p.vigia.iscas {
			if !slices.Contains(pastasIscas(c.Pastas), d) || c.Ransomware == "" {
				apagarIscas(d)
			}
		}
		p.vigia = nil
	}
	if c.Ransomware == "" {
		return
	}
	ctx, para := context.WithCancel(context.Background())
	p.parar = para
	v := novoVigia(p.ransomware)
	v.continua = p.continua
	v.armar(p.atento)
	p.vigia = v
	for _, d := range pastasIscas(c.Pastas) {
		v.porIscas(d)
	}
	for _, d := range pastasVigiadas(c.Pastas) {
		go observarPasta(ctx, d, v.evento)
	}
	p.rodando.Add(1)
	go func() {
		defer p.rodando.Done()
		t := time.NewTicker(3 * time.Second)
		defer t.Stop()
		for {
			select {
			case <-ctx.Done():
				return
			case <-t.C:
				v.conferirIscas()
				p.tique()
			}
		}
	}()
}

const (
	janelaVigia   = 60 * time.Second
	limiteExt     = 20 // arquivos renomeados com a mesma extensão estranha
	limiteCorrom  = 30 // documentos regravados antes de conferir o conteúdo
	limiteBilhete = 4  // mesmo bilhete em pastas diferentes
	duraAtencao   = 30 * time.Minute
)

// O que já estava a caminho pela rede ainda termina de gravar neste tempo.
var esperaAposIsolar = 10 * time.Second

type vigia struct {
	mu       sync.Mutex
	avisar   func(string)
	continua func(string)
	atento   time.Time
	iscas    map[string]map[string][32]byte // pasta => arquivo => resumo
	ext      map[string]map[string]time.Time
	escritos map[string]time.Time
	bilhetes map[string]map[string]time.Time
	conferiu time.Time
	calado   time.Time
}

func novoVigia(avisar func(string)) *vigia {
	return &vigia{avisar: avisar, iscas: map[string]map[string][32]byte{}, ext: map[string]map[string]time.Time{}, escritos: map[string]time.Time{}, bilhetes: map[string]map[string]time.Time{}}
}

func (v *vigia) pastas() int { v.mu.Lock(); defer v.mu.Unlock(); return len(v.iscas) }

// armar zera as contagens: só o que acontecer depois de "quando" prova que a criptografia continua.
func (v *vigia) armar(quando time.Time) {
	v.mu.Lock()
	defer v.mu.Unlock()
	v.atento = quando
	if !quando.IsZero() {
		clear(v.ext)
		clear(v.escritos)
		clear(v.bilhetes)
		v.conferiu = time.Time{}
	}
}

// Um aviso por minuto basta: depois do primeiro a máquina já está isolada.
func (v *vigia) disparar(motivo string) {
	v.mu.Lock()
	if !v.atento.IsZero() {
		passou := time.Since(v.atento)
		if passou < 0 {
			v.mu.Unlock()
			return
		}
		v.atento = time.Time{}
		if passou < duraAtencao && v.continua != nil {
			v.calado = time.Now()
			v.mu.Unlock()
			v.continua(motivo)
			return
		}
	}
	if time.Since(v.calado) < time.Minute {
		v.mu.Unlock()
		return
	}
	v.calado = time.Now()
	v.mu.Unlock()
	v.avisar(motivo)
}

// Uma no começo e outra no fim da lista: ransomware costuma seguir a ordem alfabética.
var nomesIscas = []string{"0_nao_apagar_protecao_sj.docx", "zz_nao_apagar_protecao_sj.xlsx"}

func conteudoIsca(nome string) []byte {
	var b bytes.Buffer
	z := zip.NewWriter(&b)
	w, _ := z.Create("LEIA.txt")
	fmt.Fprintf(w, "Arquivo de proteção contra vírus da Informática São José. Não apague, não abra e não renomeie. %s", nome)
	w, _ = z.CreateHeader(&zip.FileHeader{Name: "dados.bin", Method: zip.Store})
	s := sha256.Sum256([]byte(nome))
	for range 600 {
		_, _ = w.Write(s[:])
		s = sha256.Sum256(s[:])
	}
	_ = z.Close()
	return b.Bytes()
}

func (v *vigia) porIscas(pasta string) {
	if i, err := os.Stat(pasta); err != nil || !i.IsDir() {
		return
	}
	m := map[string][32]byte{}
	for _, n := range nomesIscas {
		c := conteudoIsca(n)
		arq := filepath.Join(pasta, n)
		if a, err := os.ReadFile(arq); err != nil || !bytes.Equal(a, c) {
			mostrarArquivo(arq)
			if os.WriteFile(arq, c, 0o666) != nil {
				continue
			}
		}
		esconderArquivo(arq)
		m[n] = sha256.Sum256(c)
	}
	if len(m) > 0 {
		v.mu.Lock()
		v.iscas[pasta] = m
		v.mu.Unlock()
	}
}

func apagarIscas(pasta string) {
	for _, n := range nomesIscas {
		arq := filepath.Join(pasta, n)
		if b, err := os.ReadFile(arq); err == nil && bytes.Equal(b, conteudoIsca(n)) {
			mostrarArquivo(arq)
			_ = os.Remove(arq)
		}
	}
}

func (v *vigia) conferirIscas() {
	v.mu.Lock()
	copia := map[string]map[string][32]byte{}
	for d, m := range v.iscas {
		copia[d] = m
	}
	v.mu.Unlock()
	for d, m := range copia {
		for n, h := range m {
			b, err := os.ReadFile(filepath.Join(d, n))
			if err == nil {
				if sha256.Sum256(b) != h {
					v.disparar("arquivo-isca alterado em " + d)
					v.porIscas(d)
					break
				}
				continue
			}
			if !errors.Is(err, os.ErrNotExist) {
				continue // aberto por outro programa, como antivírus ou backup
			}
			if x, _ := filepath.Glob(filepath.Join(escaparGlob(d), n+"?*")); len(x) > 0 {
				v.disparar("arquivo-isca renomeado para " + filepath.Base(x[0]) + " em " + d)
			}
			// Só apagado costuma ser gente arrumando a pasta: põe de volta.
			v.porIscas(d)
		}
	}
}

func escaparGlob(s string) string {
	if plataforma == "windows" {
		return s
	}
	return regexp.MustCompile(`([\[*?\\])`).ReplaceAllString(s, `\$1`)
}

var extDocumento = map[string]bool{".doc": true, ".docx": true, ".xls": true, ".xlsx": true, ".ppt": true, ".pptx": true, ".pdf": true, ".jpg": true, ".jpeg": true, ".png": true, ".txt": true, ".csv": true, ".zip": true, ".rar": true, ".mdb": true, ".accdb": true, ".sql": true, ".bak": true, ".fdb": true, ".gdb": true, ".xml": true, ".dwg": true, ".cdr": true, ".psd": true, ".mp4": true, ".odt": true, ".ods": true, ".pst": true}

// Começo que cada tipo de arquivo precisa ter. Documento do Office com senha usa o formato antigo.
var assinaturas = map[string][]string{".docx": {"PK", "\xD0\xCF"}, ".xlsx": {"PK", "\xD0\xCF"}, ".pptx": {"PK", "\xD0\xCF"}, ".zip": {"PK"}, ".pdf": {"%PDF"}, ".jpg": {"\xFF\xD8"}, ".jpeg": {"\xFF\xD8"}, ".png": {"\x89PNG"}}

// Extensões que programas normais acrescentam ao nome.
var extComum = map[string]bool{".tmp": true, ".bak": true, ".old": true, ".part": true, ".partial": true, ".crdownload": true, ".lnk": true, ".gz": true, ".zip": true, ".7z": true, ".rar": true, ".log": true, ".download": true, ".filepart": true, ".swp": true, ".lock": true, ".md5": true, ".sha256": true, ".p7s": true, ".url": true, ".xml": true, ".json": true}

var reBilhete = regexp.MustCompile(`(?i)(decrypt|recover|restore|ransom|how.?to|readme|unlock|resgate|recuperar|descriptografar).*\.(txt|html?|hta|rtf)$`)

func (v *vigia) evento(caminho string, novo bool) {
	b := strings.ToLower(filepath.Base(caminho))
	if strings.Contains(strings.ToLower(caminho), `\appdata\`) || strings.HasPrefix(b, "~$") || strings.HasPrefix(b, ".~") {
		return
	}
	e := filepath.Ext(b)
	agora := time.Now()
	motivo := ""
	v.mu.Lock()
	if agora.Before(v.atento) {
		v.mu.Unlock()
		return
	}
	junta := func(m map[string]map[string]time.Time, k, x string) int {
		if m[k] == nil {
			if len(m) > 2000 {
				clear(m)
			}
			m[k] = map[string]time.Time{}
		}
		if len(m[k]) < 5000 {
			m[k][x] = agora
		}
		for y, t := range m[k] {
			if agora.Sub(t) > janelaVigia {
				delete(m[k], y)
			}
		}
		return len(m[k])
	}
	var conferir []string
	switch {
	case novo && e != "" && !extComum[e] && !extDocumento[e] && extDocumento[filepath.Ext(strings.TrimSuffix(b, e))]:
		if n := junta(v.ext, e, caminho); n >= limiteExt {
			motivo = fmt.Sprintf("%d documentos renomeados para %s em 1 minuto", n, cortar(e, 30))
			delete(v.ext, e)
		}
	case novo && reBilhete.MatchString(b):
		if n := junta(v.bilhetes, b, filepath.Dir(caminho)); n >= limiteBilhete {
			motivo = fmt.Sprintf("bilhete de resgate %s em %d pastas", cortar(b, 60), n)
			delete(v.bilhetes, b)
		}
	case assinaturas[e] != nil && !slices.Contains(nomesIscas, b):
		if len(v.escritos) < 5000 {
			v.escritos[caminho] = agora
		}
		if len(v.escritos) >= limiteCorrom && agora.Sub(v.conferiu) > 5*time.Second {
			v.conferiu = agora
			for c, t := range v.escritos {
				if agora.Sub(t) > janelaVigia {
					delete(v.escritos, c)
				} else if len(conferir) < 20 {
					conferir = append(conferir, c)
				}
			}
			if len(v.escritos) < limiteCorrom {
				conferir = nil
			}
		}
	}
	v.mu.Unlock()
	if len(conferir) > 0 {
		lidos, ruins := 0, 0
		for _, c := range conferir {
			if ok, leu := comecoCerto(c); leu {
				lidos++
				if !ok {
					ruins++
				}
			}
		}
		if lidos >= 10 && ruins*10 >= lidos*7 {
			motivo = fmt.Sprintf("documentos perdendo o conteúdo: %d de %d conferidos estão embaralhados", ruins, lidos)
		}
	}
	if motivo != "" {
		v.disparar(motivo)
	}
}

func comecoCerto(arq string) (ok, leu bool) {
	f, err := os.Open(arq)
	if err != nil {
		return false, false
	}
	defer f.Close()
	b := make([]byte, 8)
	n, _ := io.ReadFull(f, b)
	// Arquivo vazio ou sendo criado não conta.
	if n < 8 {
		return false, false
	}
	for _, a := range assinaturas[strings.ToLower(filepath.Ext(arq))] {
		if bytes.HasPrefix(b, []byte(a)) {
			return true, true
		}
	}
	return false, true
}

func pastasExistentes(l []string) []string {
	r := []string{}
	for _, d := range l {
		d = filepath.Clean(d)
		if i, err := os.Stat(d); err == nil && i.IsDir() && filepath.IsAbs(d) && len(r) < 50 && !slices.Contains(r, d) {
			r = append(r, d)
		}
	}
	return r
}

func pastasIscas(extra []string) []string { return pastasExistentes(append(iscasPadrao(), extra...)) }
func pastasVigiadas(extra []string) []string {
	return pastasExistentes(append(vigiadasPadrao(), extra...))
}
