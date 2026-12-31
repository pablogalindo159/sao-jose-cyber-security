package main

import (
	"net"
	"regexp"
	"strings"
	"time"
)

// Túneis e usuários de VPN, no mesmo formato para pfSense, OPNsense e MikroTik.

type Ovpn struct {
	Nome   string  `json:"nome"`
	Papel  string  `json:"papel"` // servidor, cliente ou ponto (servidor de um túnel só)
	Ativo  bool    `json:"ativo"`
	Estado string  `json:"estado,omitempty"`
	IP     string  `json:"ip,omitempty"`
	Desde  int64   `json:"desde,omitempty"`
	Rx     float64 `json:"rx,omitempty"`
	Tx     float64 `json:"tx,omitempty"`
}

type OvpnUsuario struct {
	Servidor string `json:"servidor"`
	Tipo     string `json:"tipo"`
	Nome     string `json:"nome"`
	IP       string `json:"ip"`
	IPVpn    string `json:"ip_vpn"`
	Desde    int64  `json:"desde"`
	Rx       uint64 `json:"rx"`
	Tx       uint64 `json:"tx"`
}

type Gateway struct {
	Nome   string  `json:"nome"`
	IP     string  `json:"ip"`
	OK     bool    `json:"ok"`
	Alerta string  `json:"alerta,omitempty"`
	MS     float64 `json:"ms"`
	Perda  float64 `json:"perda"`
	// Sem monitoramento no firewall: não dá para afirmar que está no ar.
	SemMonitor bool `json:"sem_monitor,omitempty"`
}

type Certificado struct {
	Nome string `json:"nome"`
	Dias int    `json:"dias"`
}

func novoGateway(nome, ip, estado string, ms, perda float64, sem bool) Gateway {
	g := Gateway{Nome: cortar(nome, 100), IP: cortar(ip, 60), MS: ms, Perda: perda, SemMonitor: sem}
	e := strings.ToLower(estado)
	g.OK = !strings.Contains(e, "down")
	if g.OK && strings.Contains(e, "loss") {
		g.Alerta = "perda de pacotes"
	} else if g.OK && strings.Contains(e, "delay") {
		g.Alerta = "latência alta"
	}
	return g
}

var reProtoOVPN = regexp.MustCompile(`^(udp|tcp)[a-z0-9_-]*:`)

// "200.1.2.3:51234", "udp4:200.1.2.3:51234" e "[2001:db8::1]:51234" viram só o IP.
func soIP(s string) string {
	s = reProtoOVPN.ReplaceAllString(strings.TrimSpace(s), "")
	if h, _, err := net.SplitHostPort(s); err == nil {
		s = h
	}
	if net.ParseIP(s) == nil {
		return ""
	}
	return s
}

func limitarVPN(d *Dados) {
	d.Ovpn = d.Ovpn[:min(len(d.Ovpn), 100)]
	d.OvpnUsuarios = d.OvpnUsuarios[:min(len(d.OvpnUsuarios), 500)]
	d.Gateways = d.Gateways[:min(len(d.Gateways), 50)]
	d.Certificados = d.Certificados[:min(len(d.Certificados), 50)]
	for i := range d.Ovpn {
		d.Ovpn[i].Nome, d.Ovpn[i].Estado = cortar(d.Ovpn[i].Nome, 100), cortar(d.Ovpn[i].Estado, 40)
	}
	for i := range d.OvpnUsuarios {
		u := &d.OvpnUsuarios[i]
		u.Nome, u.Servidor, u.IPVpn = cortar(u.Nome, 100), cortar(u.Servidor, 100), cortar(u.IPVpn, 45)
	}
}

// ---------- OPNsense ----------

func vpnOPNsense(o *opnsense, d *Dados) {
	var r struct {
		Rows *[]map[string]any `json:"rows"`
	}
	if o.ler("POST", "/api/openvpn/service/searchSessions", `{"current":1,"rowCount":-1,"sort":{},"searchPhrase":""}`, &r) == nil && r.Rows != nil {
		d.OvpnLido = true
		visto := map[string]bool{}
		for _, x := range *r.Rows {
			nome, tipo, st := texto(x["description"]), texto(x["type"]), strings.ToLower(texto(x["status"]))
			id := texto(x["id"])
			if nome == "" {
				nome = "OpenVPN " + strings.SplitN(id, "_", 2)[0]
			}
			desde := int64(valor(x["connected_since__time_t_"]))
			if desde == 0 {
				desde = int64(valor(x["timestamp"]))
			}
			if x["is_client"] == true || valor(x["is_client"]) == 1 {
				u := texto(x["username"])
				if u == "" || u == "UNDEF" {
					u = texto(x["common_name"])
				}
				if u != "" && u != "UNDEF" {
					d.OvpnUsuarios = append(d.OvpnUsuarios, OvpnUsuario{nome, "OpenVPN", u, soIP(texto(x["real_address"])), texto(x["virtual_address"]), desde, uint64(valor(x["bytes_received"])), uint64(valor(x["bytes_sent"]))})
				}
				if !visto[nome] {
					d.Ovpn = append(d.Ovpn, Ovpn{Nome: nome, Papel: "servidor", Ativo: true})
				}
				visto[nome] = true
				continue
			}
			t := Ovpn{Nome: nome, Papel: "servidor", Ativo: st == "ok", Estado: st, Rx: valor(x["bytes_received"]), Tx: valor(x["bytes_sent"])}
			if tipo == "client" || (st != "ok" && st != "failed" && st != "") {
				t.Papel, t.IP, t.Desde = "ponto", soIP(texto(x["real_address"])), desde
				if tipo == "client" {
					t.Papel = "cliente"
				}
				// O segundo pedido grava "ok" por cima do estado quando o túnel está de pé.
				t.Ativo = st == "connected" || (st == "ok" && t.IP != "")
			}
			d.Ovpn = append(d.Ovpn, t)
		}
	}
	var g struct{ Items []map[string]any }
	if o.ler("GET", "/api/routes/gateway/status", "", &g) == nil {
		n := func(v any) float64 {
			return valor(strings.TrimRight(texto(v), " ms%~"))
		}
		for _, x := range g.Items {
			mon := texto(x["monitor"])
			d.Gateways = append(d.Gateways, novoGateway(texto(x["name"]), texto(x["address"]), texto(x["status"]), n(x["delay"]), n(x["loss"]), mon == "~" || mon == ""))
		}
	}
}

// ---------- MikroTik ----------

var servicosPPP = map[string]string{"ovpn": "OpenVPN", "l2tp": "L2TP", "pptp": "PPTP", "sstp": "SSTP"}

func simROS(s string) bool { return s == "true" || s == "yes" }

func vpnRouterOS(m *routeros, ifs []map[string]string, d *Dados) {
	l, err := m.executar("/ppp/active/print")
	if err != nil {
		return
	}
	d.OvpnLido = true
	trafego := map[string]map[string]string{}
	for _, i := range ifs {
		trafego[i["name"]] = i
	}
	agora := time.Now().Unix()
	for _, x := range l {
		tipo := servicosPPP[x["service"]]
		if tipo == "" {
			continue
		}
		i := trafego["<"+x["service"]+"-"+x["name"]+">"]
		d.OvpnUsuarios = append(d.OvpnUsuarios, OvpnUsuario{tipo, tipo, x["name"], soIP(x["caller-id"]), x["address"], agora - duracaoROS(x["uptime"]), num(i["rx-byte"]), num(i["tx-byte"])})
	}
	if l, err := m.executar("/interface/ovpn-server/server/print"); err == nil {
		for _, x := range l {
			if simROS(x["enabled"]) || (x["enabled"] == "" && x["disabled"] != "" && !simROS(x["disabled"])) {
				nome := x["name"]
				if nome == "" {
					nome = "Servidor OpenVPN"
				}
				d.Ovpn = append(d.Ovpn, Ovpn{Nome: nome, Papel: "servidor", Ativo: true})
			}
		}
	}
	if l, err := m.executar("/interface/ovpn-client/print"); err == nil {
		for _, x := range l {
			if simROS(x["disabled"]) {
				continue
			}
			i := trafego[x["name"]]
			d.Ovpn = append(d.Ovpn, Ovpn{Nome: x["name"], Papel: "cliente", Ativo: simROS(x["running"]), IP: soIP(x["connect-to"]), Rx: float64(num(i["rx-byte"])), Tx: float64(num(i["tx-byte"]))})
		}
	}
}
