package main

import (
	"context"
	"crypto/tls"
	"net"
	"net/http"
	"net/netip"
	"os/exec"
	"regexp"
	"slices"
	"strconv"
	"strings"
	"sync"
	"time"
)

type Alvo struct {
	ID    int    `json:"id"`
	IP    string `json:"ip"`
	Porta int    `json:"porta"`

	Integracao string `json:"integracao"`
	IntPorta   int    `json:"int_porta"`
	TLS        bool   `json:"tls"`
	Usuario    string `json:"usuario"`
	Senha      string `json:"senha"`
	Cert       string `json:"cert"`
	CertSSH    string `json:"cert_ssh"`
	SSHPorta   int    `json:"ssh_porta"`
}

type Verificacao struct {
	ID int  `json:"id"`
	OK bool `json:"ok"`
	MS int  `json:"ms"`
	// Só no ping: percentual de pacotes sem resposta.
	Perda *int `json:"perda,omitempty"`
}

// Testa os dispositivos indicados pelo painel, até 20 por vez.
func verificar(alvos []Alvo) []Verificacao {
	if _, err := exec.LookPath(programaPing); err != nil {
		// Sem o comando ping, não informa nada em vez de acusar queda falsa.
		alvos = slices.DeleteFunc(slices.Clone(alvos), func(a Alvo) bool { return a.Porta == 0 && a.Integracao != "site" })
	}
	r := make([]Verificacao, len(alvos))
	vagas := make(chan struct{}, 20)
	var g sync.WaitGroup
	for i, a := range alvos {
		g.Add(1)
		vagas <- struct{}{}
		go func() {
			defer func() { <-vagas; g.Done() }()
			r[i] = testar(a)
		}()
	}
	g.Wait()
	return r
}

var reDominio = regexp.MustCompile(`^([a-zA-Z0-9]([a-zA-Z0-9-]*[a-zA-Z0-9])?\.)+[a-zA-Z]{2,}$`)

// Site no ar é o que responde sem erro do servidor (5xx).
func testarSite(a Alvo) Verificacao {
	v := Verificacao{ID: a.ID}
	h := &http.Client{Timeout: 10 * time.Second, CheckRedirect: func(*http.Request, []*http.Request) error { return http.ErrUseLastResponse },
		Transport: &http.Transport{TLSClientConfig: &tls.Config{InsecureSkipVerify: true}, DisableKeepAlives: true, Proxy: http.ProxyFromEnvironment}}
	u := "https://" + a.IP
	if a.Porta > 0 {
		u += ":" + strconv.Itoa(a.Porta)
	}
	for range 2 {
		ini := time.Now()
		r, err := h.Get(u + "/")
		if err != nil {
			continue
		}
		r.Body.Close()
		if r.StatusCode < 500 {
			v.OK, v.MS = true, int(time.Since(ini).Milliseconds())
			return v
		}
	}
	return v
}

func testar(a Alvo) Verificacao {
	v := Verificacao{ID: a.ID}
	// Só endereço IP puro chega ao comando ping.
	ip, err := netip.ParseAddr(a.IP)
	if err != nil && a.Integracao == "site" && reDominio.MatchString(a.IP) {
		return testarSite(a)
	}
	if err != nil || ip.Zone() != "" {
		return v
	}
	// Segunda chance: um pacote perdido não conta como queda.
	for range 2 {
		ini := time.Now()
		if a.Porta > 0 && a.Porta < 65536 {
			c, err := net.DialTimeout("tcp", net.JoinHostPort(ip.String(), strconv.Itoa(a.Porta)), 2*time.Second)
			if err == nil {
				c.Close()
				v.OK, v.MS = true, int(time.Since(ini).Milliseconds())
				return v
			}
			continue
		}
		ctx, f := context.WithTimeout(context.Background(), 12*time.Second)
		// O código de saída não é confiável no Windows; vale a contagem das respostas.
		b, _ := exec.CommandContext(ctx, programaPing, append(argumentosPing, ip.String())...).Output()
		f()
		ms, n := lerPing(string(b))
		p := (pacotesPing - min(n, pacotesPing)) * 100 / pacotesPing
		v.Perda = &p
		if n > 0 {
			v.OK, v.MS = true, ms
			return v
		}
	}
	return v
}

const pacotesPing = 4

// Aceita a saída do Windows e do Linux em qualquer idioma: procura "=12ms", "<1ms" ou "=0.4 ms".
// "Host inacessível" não traz tempo e por isso conta como perda. Devolve a média e quantas respostas houve.
func lerPing(s string) (int, int) {
	soma, n := 0.0, 0
	for resto := s; ; {
		i := strings.Index(resto, "ms")
		if i < 0 {
			break
		}
		t := strings.TrimRight(resto[:i], " ")
		j := len(t)
		for j > 0 && (t[j-1] == '.' || t[j-1] >= '0' && t[j-1] <= '9') {
			j--
		}
		if j > 0 && j < len(t) && (t[j-1] == '=' || t[j-1] == '<') {
			if v, err := strconv.ParseFloat(t[j:], 64); err == nil {
				soma += v
				n++
			}
		}
		resto = resto[i+2:]
	}
	if n == 0 {
		return 0, 0
	}
	return int(soma / float64(n)), n
}
