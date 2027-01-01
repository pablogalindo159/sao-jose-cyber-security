package main

import (
	"bytes"
	"crypto/sha256"
	"encoding/hex"
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"net"
	"net/http"
	"net/url"
	"os"
	"strings"
	"time"
)

var errNaoAutorizado = errors.New("máquina não autorizada pelo painel")

var clienteHTTP = &http.Client{
	Timeout: 30 * time.Second,
	// O token nunca segue para outro endereço.
	CheckRedirect: func(*http.Request, []*http.Request) error { return http.ErrUseLastResponse },
}

type Ajustes struct {
	IntervaloStatus     int           `json:"intervalo_status"`
	IntervaloInventario int           `json:"intervalo_inventario"`
	Alvos               []Alvo        `json:"alvos"`
	Comandos            []Comando     `json:"comandos"`
	Servicos            []string      `json:"servicos"`
	RustDesk            *ConfRustDesk `json:"rustdesk"`
	Atualizacao         *Atualizacao  `json:"atualizacao"`
	DNS                 *RefDNS       `json:"dns"`
	Protecao            *ConfProtecao `json:"protecao"`
	Arquivos            *ConfArquivos `json:"arquivos"`
	Copia               *RefCopia     `json:"copia"`
	WinUpdate           *RefWU        `json:"win_update"`
	Nobreak             *ConfNobreak  `json:"nobreak"`
}

// Só aceita HTTPS; HTTP fica restrito a testes na própria máquina ou rede local.
func validarServidor(s string) (string, error) {
	s = strings.TrimRight(strings.TrimSpace(s), "/")
	if s != "" && !strings.Contains(s, "://") {
		s = "https://" + s
	}
	u, err := url.Parse(s)
	if err != nil || u.Host == "" || u.User != nil || u.RawQuery != "" {
		return "", errors.New("endereço do painel inválido")
	}
	if u.Scheme == "https" {
		return s, nil
	}
	if u.Scheme == "http" {
		ip := net.ParseIP(u.Hostname())
		if u.Hostname() == "localhost" || (ip != nil && (ip.IsLoopback() || ip.IsPrivate())) {
			return s, nil
		}
	}
	return "", errors.New("o painel precisa usar https://")
}

// O painel respondeu, mas recusou.
type erroPainel struct {
	texto  string
	codigo int
}

func (e *erroPainel) Error() string { return fmt.Sprintf("%s (%d)", e.texto, e.codigo) }

func enviar(base, token, rota string, corpo, resposta any) error {
	b, err := json.Marshal(corpo)
	if err != nil {
		return err
	}
	req, err := http.NewRequest("POST", base+"/api/v1/"+rota, bytes.NewReader(b))
	if err != nil {
		return err
	}
	req.Header.Set("Content-Type", "application/json")
	req.Header.Set("Accept", "application/json")
	req.Header.Set("User-Agent", "SJCyber/"+versao)
	if token != "" {
		req.Header.Set("Authorization", "Bearer "+token)
	}
	r, err := clienteHTTP.Do(req)
	if err != nil {
		return fmt.Errorf("sem conexão com o painel: %w", err)
	}
	defer r.Body.Close()
	dados, _ := io.ReadAll(io.LimitReader(r.Body, 1<<20))
	if r.StatusCode == http.StatusUnauthorized {
		return errNaoAutorizado
	}
	if r.StatusCode/100 != 2 {
		var e struct {
			Message string `json:"message"`
		}
		_ = json.Unmarshal(dados, &e)
		if e.Message == "" {
			e.Message = "resposta inesperada do painel"
		}
		return &erroPainel{e.Message, r.StatusCode}
	}
	if resposta != nil {
		if err := json.Unmarshal(dados, resposta); err != nil {
			return errors.New("o endereço respondeu, mas não parece ser o painel")
		}
	}
	return nil
}

func nomeMaquina() string {
	n, _ := os.Hostname()
	if n == "" {
		n = "sem-nome"
	}
	return cortar(n, 120)
}

func cortar(s string, n int) string {
	r := []rune(strings.ToValidUTF8(strings.TrimSpace(s), ""))
	if len(r) > n {
		r = r[:n]
	}
	return string(r)
}

func ativar(base, codigo string) error {
	base, err := validarServidor(base)
	if err != nil {
		return err
	}
	if strings.TrimSpace(codigo) == "" {
		return errors.New("informe o código de ativação")
	}
	// Confere a permissão de gravação antes de gastar o código.
	if err := prepararPasta(pastaDados()); err != nil {
		return fmt.Errorf("execute como administrador: %w", err)
	}
	id := identificador()
	if id == "" {
		return errors.New("não foi possível identificar este computador")
	}
	h := sha256.Sum256([]byte("sjcyber:" + id))
	tipo, so := sistema()
	var r struct{ UUID, Token, Cliente string }
	err = enviar(base, "", "ativar", map[string]any{
		"codigo": codigo, "identificador": hex.EncodeToString(h[:]), "nome": nomeMaquina(),
		"sistema": plataforma, "sistema_versao": cortar(so, 150), "tipo": tipo, "versao_app": versao,
	}, &r)
	if err != nil {
		return err
	}
	if len(r.Token) != 64 {
		return errors.New("o endereço respondeu, mas não parece ser o painel")
	}
	if err := gravarConfig(&Config{Servidor: base, UUID: r.UUID, Token: r.Token, Cliente: r.Cliente, AtivadoEm: time.Now()}); err != nil {
		return err
	}
	fmt.Println("Computador ativado para:", r.Cliente)
	return nil
}

func desativar() error {
	c, err := lerConfig()
	if err != nil {
		return err
	}
	clienteHTTP.Timeout = 10 * time.Second
	err = enviar(c.Servidor, c.Token, "desativar", map[string]any{}, nil)
	if e := os.Remove(caminhoConfig()); e != nil && err == nil {
		err = e
	}
	return err
}
