package main

import (
	"encoding/json"
	"os"
	"path/filepath"
	"sync"
	"time"
)

// Instalação das atualizações do Windows, pedida pelo painel com hora marcada.
type RefWU struct {
	ID        int    `json:"id"`
	Que       string `json:"que"` // seguranca ou todas
	Reiniciar bool   `json:"reiniciar"`
	Limite    int64  `json:"limite"` // depois disto, não começa nem reinicia
}

type ItemWU struct {
	Titulo string `json:"titulo"`
	OK     bool   `json:"ok"`
	Codigo string `json:"codigo,omitempty"`
}

type EstadoWU struct {
	ID        int       `json:"id"`
	Fase      string    `json:"fase"` // buscando, instalando, reiniciando, pronto, erro
	Feitas    int       `json:"feitas"`
	Total     int       `json:"total"`
	Itens     []ItemWU  `json:"itens"`
	Falta     bool      `json:"falta"` // ainda precisa reiniciar
	Reiniciou bool      `json:"reiniciou"`
	Erro      string    `json:"erro,omitempty"`
	Em        time.Time `json:"em"`
}

const segundosReinicio = 600

type atualizadorWU struct {
	mu       sync.Mutex
	estado   *EstadoWU
	pedido   RefWU
	rodando  bool
	terminou bool // pede um inventário novo

	arquivo   string
	instalar  func(que string, diz func(feitas, total int)) ([]ItemWU, bool, error)
	reiniciar func(cancelar bool) error
	ligadoEm  func() time.Time
}

func novoAtualizadorWU(exe string) *atualizadorWU {
	a := &atualizadorWU{arquivo: filepath.Join(filepath.Dir(exe), "winupdate.json"), instalar: instalarWU, reiniciar: reiniciarWU,
		ligadoEm: func() time.Time { return time.Now().Add(-time.Duration(ligadaHa()) * time.Second) }}
	a.carregar()
	return a
}

func (a *atualizadorWU) carregar() {
	b, err := os.ReadFile(a.arquivo)
	var e EstadoWU
	if err != nil || json.Unmarshal(b, &e) != nil || e.ID == 0 {
		return
	}
	switch e.Fase {
	case "buscando", "instalando":
		e.Fase, e.Erro = "erro", "Interrompida: o computador ou o app parou no meio."
	case "reiniciando":
		if a.ligadoEm().After(e.Em) {
			e.Fase, e.Reiniciou, e.Falta = "pronto", true, false
		}
	}
	a.estado = &e
	a.gravar()
}

// Chamar com mu preso.
func (a *atualizadorWU) gravar() {
	if a.estado == nil {
		_ = os.Remove(a.arquivo)
		return
	}
	b, _ := json.Marshal(a.estado)
	if os.WriteFile(a.arquivo+".tmp", b, 0o600) == nil {
		_ = os.Rename(a.arquivo+".tmp", a.arquivo)
	}
}

func (a *atualizadorWU) situacao() *EstadoWU {
	a.mu.Lock()
	defer a.mu.Unlock()
	if a.estado == nil {
		return nil
	}
	if a.estado.Fase == "reiniciando" && time.Since(a.estado.Em) > 30*time.Minute {
		a.estado.Fase, a.estado.Falta, a.estado.Erro = "pronto", true, "O reinício foi cancelado no computador."
		a.gravar()
	}
	e := *a.estado
	return &e
}

func (a *atualizadorWU) ocupado() bool {
	a.mu.Lock()
	defer a.mu.Unlock()
	return a.rodando
}

func (a *atualizadorWU) tirarTerminou() bool {
	a.mu.Lock()
	defer a.mu.Unlock()
	t := a.terminou
	a.terminou = false
	return t
}

// Chamado só depois de uma resposta boa do painel.
func (a *atualizadorWU) ajustar(ref *RefWU) {
	a.mu.Lock()
	defer a.mu.Unlock()
	if ref == nil {
		a.pedido.Reiniciar = false
		if a.rodando || a.estado == nil {
			return
		}
		if a.estado.Fase == "reiniciando" {
			if err := a.reiniciar(true); err != nil {
				registrar("Reinício não cancelado: %v", err)
			} else {
				registrar("Reinício cancelado pelo painel")
			}
		}
		a.estado = nil
		a.gravar()
		return
	}
	if a.rodando || a.estado != nil && a.estado.ID == ref.ID {
		if a.pedido.ID == ref.ID {
			a.pedido.Reiniciar = ref.Reiniciar
		}
		return
	}
	if time.Now().Unix() > ref.Limite {
		return
	}
	a.pedido, a.rodando = *ref, true
	a.estado = &EstadoWU{ID: ref.ID, Fase: "buscando", Itens: []ItemWU{}, Em: time.Now()}
	a.gravar()
	registrar("Atualizações do Windows: início (%s)", ref.Que)
	go a.rodar(ref.Que)
}

func (a *atualizadorWU) rodar(que string) {
	itens, falta, err := a.instalar(que, func(f, t int) {
		a.mu.Lock()
		defer a.mu.Unlock()
		a.estado.Fase, a.estado.Feitas, a.estado.Total = "instalando", f, t
	})
	a.mu.Lock()
	defer a.mu.Unlock()
	a.rodando, a.terminou = false, true
	e := a.estado
	for i := range itens {
		itens[i].Titulo = cortar(itens[i].Titulo, 200)
	}
	if itens != nil {
		e.Itens = itens[:min(len(itens), 200)]
	}
	e.Feitas, e.Total, e.Falta, e.Em = len(itens), max(e.Total, len(itens)), falta, time.Now()
	switch {
	case err != nil:
		e.Fase, e.Erro = "erro", cortar(err.Error(), 240)
	case falta && a.pedido.Reiniciar && time.Now().Unix() <= a.pedido.Limite:
		e.Fase = "reiniciando"
		a.gravar() // antes do pedido: o Windows pode ser rápido
		if err := a.reiniciar(false); err != nil {
			e.Fase, e.Erro = "pronto", cortar("Não consegui reiniciar: "+err.Error(), 240)
		}
	default:
		e.Fase = "pronto"
	}
	a.gravar()
	registrar("Atualizações do Windows: %s, %d de %d, falta reiniciar: %v %s", e.Fase, len(itens), e.Total, falta, e.Erro)
}
