package main

import (
	"fmt"
	"net/http"
	"net/http/httptest"
	"os"
	"strings"
	"testing"
	"time"
)

func TestSoIP(t *testing.T) {
	for e, q := range map[string]string{"200.1.2.3:51234": "200.1.2.3", "udp4:200.1.2.3:5": "200.1.2.3", "tcp4-server:200.1.2.3:5": "200.1.2.3", "[2001:db8::1]:5": "2001:db8::1", "2001:db8::1": "2001:db8::1", "10.0.0.1": "10.0.0.1", "": "", "loja.exemplo.com": ""} {
		if g := soIP(e); g != q {
			t.Errorf("%q: %q", e, g)
		}
	}
}

func TestVPNOPNsense(t *testing.T) {
	s := httptest.NewTLSServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		fmt.Fprint(w, map[string]string{
			"/api/diagnostics/system/system_resources": `{"memory":{"total":1000,"used":400}}`,
			"/api/openvpn/service/searchSessions": `{"rows":[
			 {"id":"1_200.1.2.3:5000","type":"server","description":"Acesso","status":"ok","is_client":true,"common_name":"ana-cert","username":"ana","real_address":"200.1.2.3:5000","virtual_address":"10.8.0.2","bytes_received":"100","bytes_sent":"200","connected_since__time_t_":"1767200000"},
			 {"id":"1_200.1.2.4:5000","type":"server","description":"Acesso","status":"ok","is_client":true,"common_name":"beto","username":"UNDEF","real_address":"200.1.2.4:5000","virtual_address":"10.8.0.3","bytes_received":"1","bytes_sent":"2","connected_since__time_t_":"1767200001"},
			 {"id":"1_200.1.2.5:5000","type":"server","description":"Acesso","status":"ok","is_client":true,"common_name":"UNDEF","username":"UNDEF"},
			 {"id":"2","type":"server","description":"Filial","status":"connected","real_address":"198.51.100.4","timestamp":1767200002,"is_client":null},
			 {"id":"3","type":"client","description":"Matriz","status":"reconnecting","is_client":null},
			 {"id":"4","type":"server","description":"Parado","status":null,"is_client":null}]}`,
			"/api/routes/gateway/status": `{"items":[{"name":"WAN","address":"1.1.1.1","status":"none","loss":"0.0 %","delay":"12.5 ms","monitor":"8.8.8.8"},{"name":"WAN2","address":"~","status":"down","loss":"100.0 %","delay":"~","monitor":"9.9.9.9"},{"name":"LAN","status":"none","loss":"~","delay":"~","monitor":"~"}],"status":"ok"}`,
		}[r.URL.Path])
	}))
	defer s.Close()
	d, _, _, err := coletarOPNsense(alvoDe(t, s.URL))
	if err != nil || !d.OvpnLido {
		t.Fatal(err, d)
	}
	if len(d.OvpnUsuarios) != 2 || d.OvpnUsuarios[0].Nome != "ana" || d.OvpnUsuarios[0].IP != "200.1.2.3" || d.OvpnUsuarios[0].Desde != 1767200000 || d.OvpnUsuarios[1].Nome != "beto" {
		t.Errorf("%+v", d.OvpnUsuarios)
	}
	r := ""
	for _, x := range d.Ovpn {
		r += fmt.Sprintf("%s/%s/%v ", x.Nome, x.Papel, x.Ativo)
	}
	if r != "Acesso/servidor/true Filial/ponto/true Matriz/cliente/false Parado/servidor/false " {
		t.Error(r)
	}
	if g := d.Gateways; len(g) != 3 || !g[0].OK || g[0].MS != 12.5 || g[1].OK || g[1].Perda != 100 || !g[2].SemMonitor {
		t.Errorf("%+v", g)
	}
}

func TestVPNMikroTik(t *testing.T) {
	var log []string
	d, _, _, err := coletarRouterOS(mikrotikFalso(t, &log))
	if err != nil || !d.OvpnLido {
		t.Fatal(err)
	}
	if len(d.OvpnUsuarios) != 2 || d.OvpnUsuarios[0].Tipo != "OpenVPN" || d.OvpnUsuarios[0].Rx != 77 || d.OvpnUsuarios[1].Tipo != "L2TP" || time.Now().Unix()-d.OvpnUsuarios[0].Desde < 3600 {
		t.Errorf("%+v", d.OvpnUsuarios)
	}
	if len(d.Ovpn) != 2 || d.Ovpn[0].Papel != "servidor" || d.Ovpn[1].Nome != "ovpn-matriz" || d.Ovpn[1].Ativo {
		t.Errorf("%+v", d.Ovpn)
	}
}

func TestFalhasPFSense(t *testing.T) {
	a := []string{"Dec 31 10:00:00 fw php-fpm[1]: /index.php: Successful login for user 'admin' from: 192.168.0.5 (Local Database)"}
	b := append(a, "Dec 31 10:01:00 fw php-fpm[1]: /index.php: webConfigurator authentication error for user 'root' from: 203.0.113.7", "Dec 31 10:02:00 fw sshd[9]: Failed password for invalid user teste from 203.0.113.8 port 5 ssh2")
	if ev := falhasPFSense(501, b); ev != nil {
		t.Error("histórico antigo virou evento")
	}
	estado.digests[501] = a[0]
	ev := falhasPFSense(501, b)
	if len(ev) != 2 || ev[1].Usuario != "root" || ev[1].IP != "203.0.113.7" || ev[0].Usuario != "teste" || ev[0].IP != "203.0.113.8" {
		t.Errorf("%+v", ev)
	}
	if ev := falhasPFSense(501, b); len(ev) != 0 {
		t.Error("repetiu")
	}
}

// Contra um sshd de verdade, com a linha gerada pelo painel. Ver SJ_PF_* no ambiente.
func TestPFSenseReal(t *testing.T) {
	if os.Getenv("SJ_PF_PORTA") == "" {
		t.Skip()
	}
	a := Alvo{ID: 9, IP: "127.0.0.1", IntPorta: int(num(os.Getenv("SJ_PF_PORTA"))), Integracao: "pfsense", Usuario: "root", Senha: os.Getenv("SJ_PF_CHAVE")}
	d, cert, _, err := coletarPFSense(a)
	if err != nil {
		t.Fatal(err)
	}
	t.Logf("%+v", *d)
	a.Cert = cert
	b, _, err := copiarPFSense(a)
	if err != nil || !strings.Contains(string(b), "</pfsense>") {
		t.Error(err)
	}
	for _, x := range []string{"id", "dados; id", "", "sh"} {
		if b, _, err := pedirPFSense(a, x, 1000); err == nil || len(b) > 0 {
			t.Errorf("%q passou: %s", x, b)
		}
	}
	a.Cert = strings.Repeat("0", 64)
	if _, _, err := pedirPFSense(a, "dados", 1<<20); err == nil || !strings.Contains(err.Error(), "mudou") {
		t.Error(err)
	}
	a.Cert, a.Senha = "", "ed25519:"+strings.Repeat("A", 43)+"="
	if _, _, err := pedirPFSense(a, "dados", 1<<20); err == nil || !strings.Contains(err.Error(), "recusou a chave") {
		t.Error(err)
	}
}
