package main

import (
	"context"
	"encoding/json"
	"errors"
	"fmt"
	"os"
	"path/filepath"
	"strconv"
	"strings"
	"sync"
	"time"

	"github.com/gosnmp/gosnmp"
)

// Situação do nobreak, lida pelo cabo USB ou pela rede.
type Nobreak struct {
	Bateria bool `json:"bateria"`           // faltou energia: está na bateria
	Pct     *int `json:"pct,omitempty"`     // carga da bateria
	Minutos *int `json:"minutos,omitempty"` // tempo que o nobreak calcula que ainda aguenta
	Carga   *int `json:"carga,omitempty"`   // quanto da potência está em uso
	Fraca   bool `json:"fraca,omitempty"`   // o próprio nobreak avisou que vai acabar
	Trocar  bool `json:"trocar,omitempty"`  // a bateria pede troca
}

// Regra de desligamento deste computador. Zero desliga a regra.
type ConfNobreak struct {
	Pct     int   `json:"pct"`
	Minutos int   `json:"minutos"`
	Alvo    *Alvo `json:"alvo"` // nobreak na rede; nulo usa o do cabo USB
}

// Tempo entre a ordem e o desligamento: dá para fechar arquivos e, se a energia voltar, cancelar.
const segundosEnergia = 120

func (c ConfNobreak) ativa() bool { return c.Pct > 0 || c.Minutos > 0 }

func (c ConfNobreak) desligar(n Nobreak, ha time.Duration) bool {
	if !c.ativa() || !n.Bateria {
		return false
	}
	return n.Fraca || c.Pct > 0 && n.Pct != nil && *n.Pct <= c.Pct || c.Minutos > 0 && ha >= time.Duration(c.Minutos)*time.Minute
}

// Roda à parte do envio ao painel: na falta de energia a internet costuma cair junto.
type vigiaNobreak struct {
	mu       sync.Mutex
	conf     *ConfNobreak
	usb      *Nobreak
	eventos  []Evento
	desde    time.Time // início da falta de energia
	seguidas int
	pedido   bool
	arquivo  string

	lerUSB   func() (*Nobreak, error)
	lerRede  func(Alvo) (*Nobreak, error)
	desligar func(string) error
	cancelar func() error
	agora    func() time.Time
}

func novoVigiaNobreak() *vigiaNobreak {
	v := &vigiaNobreak{arquivo: filepath.Join(pastaDados(), "energia.json"), lerUSB: nobreakUSB, lerRede: lerNobreakRede, desligar: desligarEnergia, cancelar: cancelarDesligar, agora: time.Now}
	// O aviso pode não ter saído antes de desligar: conta agora.
	if b, err := os.ReadFile(v.arquivo); err == nil {
		var e Evento
		if json.Unmarshal(b, &e) == nil && e.Tipo != "" {
			v.eventos = append(v.eventos, e)
		}
	}
	return v
}

func (v *vigiaNobreak) rodar(ctx context.Context) {
	for {
		v.conferir()
		if !espera(ctx, 15*time.Second) {
			return
		}
	}
}

func (v *vigiaNobreak) ajustar(c *ConfNobreak) {
	v.mu.Lock()
	defer v.mu.Unlock()
	if c != nil && !c.ativa() {
		c = nil
	}
	v.conf = c
}

func (v *vigiaNobreak) situacao() *Nobreak {
	v.mu.Lock()
	defer v.mu.Unlock()
	return v.usb
}

func (v *vigiaNobreak) tirarEventos() []Evento {
	v.mu.Lock()
	defer v.mu.Unlock()
	e := v.eventos
	v.eventos = nil
	return e
}

// O painel recebeu o aviso do desligamento.
func (v *vigiaNobreak) entregue(l []Evento) {
	for _, e := range l {
		if e.Tipo == "energia_desligou" {
			_ = os.Remove(v.arquivo)
		}
	}
}

func (v *vigiaNobreak) conferir() {
	v.mu.Lock()
	conf := v.conf
	v.mu.Unlock()
	usb, err := v.lerUSB()
	n := usb
	if conf != nil && conf.Alvo != nil {
		n, err = v.lerRede(*conf.Alvo)
	}
	v.mu.Lock()
	defer v.mu.Unlock()
	v.usb = usb
	if conf == nil {
		v.desistir("a regra foi desligada")
		v.desde, v.seguidas = time.Time{}, 0
		return
	}
	switch {
	case err != nil && v.desde.IsZero(), err == nil && n == nil:
		// Sem leitura e sem falta de energia conhecida: nunca desliga no escuro.
		return
	case err != nil:
		// Perdeu o contato já na bateria (o switch apagou): segue contando o tempo.
		n = &Nobreak{Bateria: true}
	case !n.Bateria:
		v.desistir("a energia voltou")
		v.desde, v.seguidas = time.Time{}, 0
		return
	}
	if v.desde.IsZero() {
		v.desde = v.agora()
	}
	ha := v.agora().Sub(v.desde)
	if !conf.desligar(*n, ha) {
		v.seguidas = 0
		return
	}
	// Duas leituras seguidas: uma leitura errada não desliga servidor.
	if v.seguidas++; v.seguidas < 2 || v.pedido {
		return
	}
	motivo := fmt.Sprintf("sem energia há %d min", int(ha.Minutes()))
	if n.Pct != nil {
		motivo += fmt.Sprintf(", bateria em %d%%", *n.Pct)
	}
	e := Evento{Tipo: "energia_desligou", Detalhe: motivo, Quantidade: 1}
	if err := v.desligar(motivo); err != nil {
		registrar("Nobreak: não desligou: %v", err)
		v.seguidas = 0
		return
	}
	v.pedido = true
	registrar("Nobreak: desligando em %d s (%s)", segundosEnergia, motivo)
	v.eventos = append(v.eventos, e)
	if b, err := json.Marshal(e); err == nil {
		if prepararPasta(filepath.Dir(v.arquivo)) == nil {
			_ = os.WriteFile(v.arquivo, b, 0o600)
		}
	}
}

func (v *vigiaNobreak) desistir(motivo string) {
	if !v.pedido {
		return
	}
	if err := v.cancelar(); err != nil {
		// Alguém pode ter cancelado à mão; insistir não muda nada.
		registrar("Nobreak: cancelamento do desligamento: %v", err)
	}
	v.pedido = false
	_ = os.Remove(v.arquivo)
	registrar("Nobreak: desligamento cancelado, %s", motivo)
	v.eventos = append(v.eventos, Evento{Tipo: "energia_cancelou", Detalhe: "Desligamento cancelado: " + motivo, Quantidade: 1})
}

// ---------- Nobreak na rede ----------

const (
	upsBateria  = ".1.3.6.1.2.1.33.1.2.1.0" // 2 normal, 3 fraca, 4 acabou
	upsMinutos  = ".1.3.6.1.2.1.33.1.2.3.0"
	upsPct      = ".1.3.6.1.2.1.33.1.2.4.0"
	upsSaida    = ".1.3.6.1.2.1.33.1.4.1.0" // 5 bateria
	upsCarga    = ".1.3.6.1.2.1.33.1.4.4.1.5.1"
	apcBateria  = ".1.3.6.1.4.1.318.1.1.1.2.1.1.0" // 2 normal, 3 fraca, 4 em falha
	apcPct      = ".1.3.6.1.4.1.318.1.1.1.2.2.1.0"
	apcTempo    = ".1.3.6.1.4.1.318.1.1.1.2.2.3.0"
	apcTrocar   = ".1.3.6.1.4.1.318.1.1.1.2.2.4.0" // 2 precisa trocar
	apcSaida    = ".1.3.6.1.4.1.318.1.1.1.4.1.1.0" // 3 bateria
	apcCarga    = ".1.3.6.1.4.1.318.1.1.1.4.2.3.0"
	snmpDesligo = "nobreak não respondeu por SNMP"
)

// Padrão dos nobreaks (RFC 1628) e o próprio da APC. Nulo quando o equipamento não é um nobreak.
func nobreakSNMP(s *gosnmp.GoSNMP) (*Nobreak, error) {
	l := map[string]int64{}
	for _, oids := range [][]string{{upsBateria, upsMinutos, upsPct, upsSaida, upsCarga}, {apcBateria, apcPct, apcTempo, apcTrocar, apcSaida, apcCarga}} {
		r, err := s.Get(oids)
		if err != nil {
			return nil, err
		}
		for _, p := range r.Variables {
			switch p.Type {
			case gosnmp.Integer, gosnmp.Gauge32, gosnmp.Counter32, gosnmp.TimeTicks, gosnmp.Uinteger32:
				l[p.Name] = gosnmp.ToBigInt(p.Value).Int64()
			}
		}
	}
	saida, temU := l[upsSaida]
	apc, temA := l[apcSaida]
	if !temU && !temA {
		return nil, nil
	}
	pega := func(max int64, oids ...string) *int {
		for _, o := range oids {
			if v, ok := l[o]; ok && v >= 0 && v <= max {
				i := int(v)
				return &i
			}
		}
		return nil
	}
	n := &Nobreak{Bateria: saida == 5 || apc == 3, Pct: pega(100, upsPct, apcPct), Minutos: pega(100000, upsMinutos), Carga: pega(1000, upsCarga, apcCarga)}
	if v, ok := l[apcTempo]; ok && n.Minutos == nil {
		m := int(v / 6000)
		n.Minutos = &m
	}
	n.Fraca = n.Bateria && (l[upsBateria] == 3 || l[upsBateria] == 4 || l[apcBateria] == 3)
	n.Trocar = l[apcTrocar] == 2 || l[apcBateria] == 4
	return n, nil
}

func lerNobreakRede(a Alvo) (*Nobreak, error) {
	porta := a.IntPorta
	if porta == 0 {
		porta = 161
	}
	s := &gosnmp.GoSNMP{Target: a.IP, Port: uint16(porta), Community: a.Senha, Version: gosnmp.Version2c, Timeout: 3 * time.Second, Retries: 1, MaxOids: 40}
	if err := s.Connect(); err != nil {
		return nil, err
	}
	defer s.Conn.Close()
	n, err := nobreakSNMP(s)
	if err == nil && n == nil {
		err = errors.New(snmpDesligo)
	}
	return n, err
}

// Resposta do comando upsc, do NUT, o programa de nobreak do Linux.
func lerNUT(t string) *Nobreak {
	d := map[string]string{}
	for _, l := range strings.Split(t, "\n") {
		if k, v, ok := strings.Cut(l, ":"); ok {
			d[strings.TrimSpace(k)] = strings.TrimSpace(v)
		}
	}
	st := " " + d["ups.status"] + " "
	if strings.TrimSpace(st) == "" {
		return nil
	}
	num := func(k string, div float64) *int {
		f, err := strconv.ParseFloat(d[k], 64)
		if err != nil || f < 0 {
			return nil
		}
		i := int(f / div)
		return &i
	}
	n := &Nobreak{Bateria: strings.Contains(st, " OB "), Trocar: strings.Contains(st, " RB "), Pct: num("battery.charge", 1), Minutos: num("battery.runtime", 60), Carga: num("ups.load", 1)}
	n.Fraca = n.Bateria && strings.Contains(st, " LB ")
	return n
}
