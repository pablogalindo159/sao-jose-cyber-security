package main

import (
	"context"
	"crypto/rand"
	"encoding/json"
	"errors"
	"math/big"
	"os"
	"path/filepath"
	"sync"
	"time"
)

// Senha temporária que a pessoa gera no próprio computador para ditar ao suporte.
// Ela ocupa o lugar da senha do painel por poucos minutos; depois, a do painel volta.

const duraSenhaLocal = 10 * time.Minute

type respostaSenhaLocal struct {
	Senha string    `json:"senha,omitempty"`
	Ate   time.Time `json:"ate"`
	Erro  string    `json:"erro,omitempty"`
}

type senhaLocal struct {
	mu       sync.Mutex
	painel   string // última senha que o painel definiu
	painelEm time.Time
	atual    string
	ate      time.Time
	usos     int

	// Trocados nos testes.
	arquivo     string
	trocar      func(string) error
	guardar     func([]byte) ([]byte, error)
	abrirGuarda func([]byte) ([]byte, error)
}

func novaSenhaLocal() *senhaLocal {
	return &senhaLocal{arquivo: filepath.Join(pastaDados(), "acesso.bin"), trocar: definirSenhaRemota, guardar: cifrarLocal, abrirGuarda: decifrarLocal}
}

var senhaDoSuporte = novaSenhaLocal()

type guardaSenha struct {
	Painel string    `json:"painel"`
	Ate    time.Time `json:"ate"`
}

// Chamar com mu preso. O arquivo fica cifrado, na pasta que só o sistema e administradores leem.
func (s *senhaLocal) gravar() error {
	b, _ := json.Marshal(guardaSenha{s.painel, s.ate})
	c, err := s.guardar(b)
	if err != nil {
		return err
	}
	if err = os.WriteFile(s.arquivo+".tmp", c, 0o600); err != nil {
		return err
	}
	return os.Rename(s.arquivo+".tmp", s.arquivo)
}

// Se o serviço parou com uma senha temporária valendo, ela acaba agora.
func (s *senhaLocal) carregar() {
	s.mu.Lock()
	defer s.mu.Unlock()
	b, err := os.ReadFile(s.arquivo)
	if err == nil {
		b, err = s.abrirGuarda(b)
	}
	var g guardaSenha
	if err != nil || json.Unmarshal(b, &g) != nil {
		return
	}
	s.painel, s.ate = g.Painel, g.Ate
	if !s.ate.IsZero() {
		s.voltar()
	}
}

func (s *senhaLocal) doPainel(senha string) error {
	if !reSenhaRemota.MatchString(senha) {
		return errors.New("senha inválida")
	}
	s.mu.Lock()
	defer s.mu.Unlock()
	if err := s.trocar(senha); err != nil {
		return err
	}
	s.painel, s.painelEm, s.atual, s.ate = senha, time.Now(), "", time.Time{}
	return s.gravar()
}

// Sem letras e números que se confundem ao falar.
const letrasSenha = "abcdefghjkmnpqrstuvwxyz23456789"

func sortear(n int) string {
	b := make([]byte, n)
	for i := range b {
		k, err := rand.Int(rand.Reader, big.NewInt(int64(len(letrasSenha))))
		if err != nil {
			panic(err)
		}
		b[i] = letrasSenha[k.Int64()]
	}
	return string(b)
}

func (s *senhaLocal) gerar() respostaSenhaLocal {
	s.mu.Lock()
	defer s.mu.Unlock()
	if s.atual != "" && time.Until(s.ate) > time.Minute {
		return respostaSenhaLocal{Senha: s.atual, Ate: s.ate}
	}
	// O técnico acabou de receber a senha dele no painel: trocar agora o deixaria de fora.
	if time.Since(s.painelEm) < 3*time.Minute {
		return respostaSenhaLocal{Erro: "O suporte já está entrando. Aguarde."}
	}
	antes := s.ate
	nova := sortear(8)
	s.ate = time.Now().Add(duraSenhaLocal)
	// Grava antes de trocar: se faltar energia, ao ligar a temporária é desfeita.
	if err := s.gravar(); err != nil {
		s.ate = antes
		registrar("Senha temporária: %v", err)
		return respostaSenhaLocal{Erro: "Não foi possível gerar. Ligue para o suporte."}
	}
	if err := s.trocar(nova); err != nil {
		registrar("Senha temporária: %v", err)
		return respostaSenhaLocal{Erro: "Não foi possível gerar. Ligue para o suporte."}
	}
	s.atual = nova
	s.usos++
	registrar("Senha temporária de acesso gerada neste computador")
	return respostaSenhaLocal{Senha: nova, Ate: s.ate}
}

// Chamar com mu preso. Se falhar, tenta de novo na próxima volta.
func (s *senhaLocal) voltar() {
	senha := s.painel
	if senha == "" {
		senha = sortear(40)
	}
	if err := s.trocar(senha); err != nil {
		registrar("Senha temporária não encerrada, tentando de novo: %v", err)
		return
	}
	s.painel, s.atual, s.ate = senha, "", time.Time{}
	if err := s.gravar(); err != nil {
		registrar("Senha temporária: %v", err)
	}
}

func (s *senhaLocal) vencer() {
	s.mu.Lock()
	defer s.mu.Unlock()
	if !s.ate.IsZero() && !time.Now().Before(s.ate) {
		s.voltar()
	}
}

func (s *senhaLocal) tirarEventos() []Evento {
	s.mu.Lock()
	defer s.mu.Unlock()
	if s.usos == 0 {
		return nil
	}
	e := Evento{Tipo: "acesso_local", Detalhe: "Senha temporária gerada no próprio computador", Quantidade: s.usos}
	s.usos = 0
	return []Evento{e}
}

func (s *senhaLocal) rodar(ctx context.Context) {
	s.carregar()
	go servirSenhaLocal(ctx, s.gerar)
	t := time.NewTicker(10 * time.Second)
	defer t.Stop()
	for {
		select {
		case <-ctx.Done():
			return
		case <-t.C:
			s.vencer()
		}
	}
}
