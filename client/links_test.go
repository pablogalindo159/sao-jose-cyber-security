package main

import (
	"encoding/json"
	"errors"
	"fmt"
	"net/http"
	"net/http/httptest"
	"net/url"
	"strconv"
	"strings"
	"testing"
)

// OPNsense de mentira com a mesma regra de escolha do verdadeiro: upstream primeiro, depois menor prioridade.
func TestTrocaDeLinkNoOPNsense(t *testing.T) {
	type gw struct {
		nome, uuid string
		prio       int
		up         bool
	}
	gs := []*gw{{"WAN_DHCP", "WAN_DHCP", 254, false}, {"WAN2_GW", "11111111-1111-1111-1111-111111111111", 254, false}}
	ativo := "WAN_DHCP"
	h := httptest.NewTLSServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		switch {
		case strings.HasSuffix(r.URL.Path, "/searchGateway"):
			rows := []map[string]any{{"name": "Null4", "ipprotocol": "inet", "if": "lo0", "priority": "255"}, {"name": "VPN", "ipprotocol": "inet", "if": "wg0", "priority": 1}}
			for _, g := range gs {
				rows = append(rows, map[string]any{"name": g.nome, "uuid": g.uuid, "priority": strconv.Itoa(g.prio), "upstream": g.up, "defaultgw": g.nome == ativo, "ipprotocol": "inet", "if": "vtnet0", "interface": "wan", "interface_descr": "WAN", "weight": "1", "monitor_disable": "1", "label_class": "fa fa-plug text-success", "disabled": false})
			}
			_ = json.NewEncoder(w).Encode(map[string]any{"rows": rows})
		case strings.Contains(r.URL.Path, "/setGateway/"):
			var b struct {
				G map[string]string `json:"gateway_item"`
			}
			_ = json.NewDecoder(r.Body).Decode(&b)
			id := r.URL.Path[strings.LastIndex(r.URL.Path, "/")+1:]
			for _, g := range gs {
				if g.uuid == id {
					if g.uuid == g.nome && (b.G["name"] != g.nome || b.G["interface"] != "wan") {
						t.Errorf("gateway automático salvo sem os dados: %v", b.G)
					}
					g.prio, _ = strconv.Atoi(b.G["priority"])
					g.up = b.G["defaultgw"] == "1"
					g.uuid = "2222-" + g.nome
					fmt.Fprint(w, `{"result":"saved"}`)
					return
				}
			}
			fmt.Fprint(w, `{"result":"failed"}`)
		case strings.HasSuffix(r.URL.Path, "/reconfigure"):
			m := gs[0]
			for _, g := range gs[1:] {
				if g.up != m.up && g.up || g.up == m.up && g.prio < m.prio {
					m = g
				}
			}
			ativo = m.nome
			fmt.Fprint(w, `{"status":"ok"}`)
		}
	}))
	defer h.Close()
	u, _ := url.Parse(h.URL)
	p, _ := strconv.Atoi(u.Port())
	a := Alvo{IP: u.Hostname(), IntPorta: p, Usuario: "k", Senha: "s"}
	antes, esp := testarSaida, esperaOPN
	defer func() { testarSaida, esperaOPN = antes, esp }()
	esperaOPN = 0
	testarSaida = func() error { return nil }
	d := &Dados{}
	o, tr := clienteOPNsense(a)
	defer tr.CloseIdleConnections()
	if lerLinksOPN(o, d); len(d.Links) != 2 || !d.Links[0].Uso || !d.Links[0].Principal {
		t.Fatalf("%+v", d.Links)
	}
	for range 3 {
		for _, n := range []string{"WAN2_GW", "WAN_DHCP"} {
			if err := linksOPNsense(a, n); err != nil || ativo != n {
				t.Fatal(n, ativo, err)
			}
		}
	}
	if gs[0].prio > 255 || gs[1].prio > 255 || gs[0].prio < 250 {
		t.Fatalf("prioridade andou: %+v %+v", gs[0], gs[1])
	}
	x, y := gs[0].prio, gs[1].prio
	testarSaida = func() error { return errors.New("caiu") }
	if err := linksOPNsense(a, "WAN2_GW"); err == nil || !strings.Contains(err.Error(), "Voltei") || ativo != "WAN_DHCP" || gs[0].prio != x || gs[1].prio != y {
		t.Fatal(err, ativo, gs[0], gs[1])
	}
	if linksOPNsense(a, "NADA") == nil {
		t.Fatal("aceitou link que não existe")
	}
}

func TestPedidoDeBalanceamento(t *testing.T) {
	bom := map[string]string{"interface": "ether2", "down": "100", "up": "50", "liga": "90", "volta": "70", "pesados": "youtube.com", "pcs": "192.168.0.5,192.168.9.0/24"}
	p, err := lerPedidoLinks(bom)
	if err != nil || len(p.pcs) != 2 {
		t.Fatal(err)
	}
	s := scriptLinks("SJ-LINK 1", "ether1", linkROS{Link: Link{ID: "ether2"}, dhcp: true}, p)
	// 90% de 100 Mbps em 30 segundos.
	if !strings.Contains(s, "($dr>337500000)") || !strings.Contains(s, "($dt<131250000)") || strings.Contains(s, ":global") {
		t.Fatal(s)
	}
	for k, v := range map[string]string{"down": "0", "liga": "60", "pesados": "a;b\"c.com", "pcs": "x"} {
		r := map[string]string{}
		for a, b := range bom {
			r[a] = b
		}
		r[k] = v
		if _, err := lerPedidoLinks(r); err == nil {
			t.Error("aceitou", k, v)
		}
	}
}
