package main

import (
	"errors"
	"os"
	"path/filepath"
	"regexp"
	"testing"
	"time"
)

func TestSenhaTemporaria(t *testing.T) {
	var agora string
	var falha error
	igual := func(b []byte) ([]byte, error) { return b, nil }
	nova := func(arq string) *senhaLocal {
		return &senhaLocal{arquivo: arq, guardar: igual, abrirGuarda: igual, trocar: func(s string) error {
			if falha == nil {
				agora = s
			}
			return falha
		}}
	}
	arq := filepath.Join(t.TempDir(), "acesso.bin")
	s := nova(arq)
	const fixa = "SenhaFixaDoPainel1234567"
	if s.doPainel("curta") == nil {
		t.Error("senha do painel precisa ser longa")
	}
	if err := s.doPainel(fixa); err != nil || agora != fixa {
		t.Fatal(err)
	}
	if r := s.gerar(); r.Erro == "" || agora != fixa {
		t.Fatal("não pode trocar com o suporte entrando")
	}
	s.painelEm = time.Now().Add(-time.Hour)
	r := s.gerar()
	if r.Erro != "" || agora != r.Senha || !regexp.MustCompile(`^[a-z2-9]{8}$`).MatchString(r.Senha) || time.Until(r.Ate) > duraSenhaLocal {
		t.Fatalf("%+v", r)
	}
	if x := s.gerar(); x.Senha != r.Senha {
		t.Error("clicar de novo devolve a mesma")
	}
	if e := s.tirarEventos(); len(e) != 1 || e[0].Quantidade != 1 || s.tirarEventos() != nil {
		t.Errorf("%+v", e)
	}
	s.vencer()
	if agora != r.Senha {
		t.Error("venceu cedo")
	}
	// Vence com o acesso remoto fora do ar: continua tentando.
	s.ate = time.Now().Add(-time.Second)
	falha = errors.New("parado")
	s.vencer()
	falha = nil
	s.vencer()
	if agora != fixa || !s.ate.IsZero() {
		t.Error("a senha do painel deveria voltar")
	}
	// O serviço parou com a temporária valendo.
	r = s.gerar()
	n := nova(arq)
	n.carregar()
	if agora != fixa || n.painel != fixa {
		t.Errorf("depois de reiniciar: %q", agora)
	}
	// Painel troca no meio: a temporária acaba.
	s = nova(arq)
	s.gerar()
	if err := s.doPainel("OutraSenhaDoPainel123456"); err != nil || s.atual != "" || !s.ate.IsZero() {
		t.Error("a do painel tem prioridade")
	}
	// Sem senha do painel conhecida, vira uma que ninguém sabe.
	_ = os.Remove(arq)
	s = nova(arq)
	r = s.gerar()
	s.ate = time.Now().Add(-time.Second)
	s.vencer()
	if agora == r.Senha || len(agora) != 40 {
		t.Errorf("%q", agora)
	}
}
