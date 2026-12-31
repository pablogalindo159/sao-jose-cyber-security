package main

import (
	"net"
	"regexp"
	"strings"
)

type Evento struct {
	Tipo        string `json:"tipo"`
	Usuario     string `json:"usuario,omitempty"`
	IP          string `json:"ip,omitempty"`
	Detalhe     string `json:"detalhe,omitempty"`
	Quantidade  int    `json:"quantidade"`
	Dispositivo int    `json:"dispositivo,omitempty"`
}

type Vizinho struct {
	IP  string `json:"ip"`
	MAC string `json:"mac"`
}

type VM struct {
	Nome    string `json:"nome"`
	Estado  string `json:"estado"`
	CPU     int    `json:"cpu"`
	Memoria uint64 `json:"memoria"`
}

// Junta repetições: 500 senhas erradas viram uma linha com quantidade 500.
func juntarEventos(l []Evento) []Evento {
	pos := map[Evento]int{}
	r := []Evento{}
	for _, e := range l {
		q := max(e.Quantidade, 1)
		e.Quantidade = 0
		if i, ok := pos[e]; ok {
			r[i].Quantidade += q
			continue
		}
		if len(r) >= 200 {
			break
		}
		pos[e] = len(r)
		e.Quantidade = q
		r = append(r, e)
	}
	return r
}

var reMAC = regexp.MustCompile(`(?i)\b([0-9a-f]{2}(?:[:-][0-9a-f]{2}){5})\b`)

func lerVizinhos(tabela string) []Vizinho {
	r := []Vizinho{}
	vistos := map[string]bool{}
	for _, l := range strings.Split(tabela, "\n") {
		c, m := strings.Fields(l), reMAC.FindString(l)
		if len(c) == 0 || m == "" {
			continue
		}
		ip := net.ParseIP(c[0]).To4()
		m = strings.ToLower(strings.ReplaceAll(m, "-", ":"))
		if ip == nil || ip.IsMulticast() || ip[3] == 255 || m == "00:00:00:00:00:00" || m == "ff:ff:ff:ff:ff:ff" || strings.HasPrefix(m, "01:00:5e") || vistos[m] || len(r) >= 1000 {
			continue
		}
		vistos[m] = true
		r = append(r, Vizinho{ip.String(), m})
	}
	return r
}

var reServico = regexp.MustCompile(`^[\p{L}\p{N}_@$][\p{L}\p{N}_@.$ \-]{0,99}$`)

func estadoServicos(nomes []string) []Servico {
	r := []Servico{}
	for _, n := range nomes {
		if reServico.MatchString(n) && len(r) < 50 {
			r = append(r, Servico{Nome: n, Ativo: servicoAtivo(n)})
		}
	}
	return r
}
