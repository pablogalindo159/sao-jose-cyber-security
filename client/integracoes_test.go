package main

import (
	"bufio"
	"bytes"
	"crypto/ed25519"
	"crypto/sha256"
	"encoding/base64"
	"encoding/hex"
	"fmt"
	"net"
	"net/http"
	"net/http/httptest"
	"net/url"
	"slices"
	"strconv"
	"strings"
	"testing"
	"time"

	"golang.org/x/crypto/ssh"
)

func TestPalavras(t *testing.T) {
	for _, n := range []int{0, 5, 127, 128, 16383, 16384, 100000} {
		var b bytes.Buffer
		s := strings.Repeat("a", n)
		if err := escreverPalavra(&b, s); err != nil {
			t.Fatal(err)
		}
		if r, err := lerPalavra(bufio.NewReader(&b)); err != nil || r != s {
			t.Errorf("tamanho %d: %v", n, err)
		}
	}
}

// MikroTik simulado: responde como a documentação do protocolo descreve.
func mikrotikFalso(t *testing.T, log *[]string) Alvo {
	l, err := net.Listen("tcp", "127.0.0.1:0")
	if err != nil {
		t.Fatal(err)
	}
	t.Cleanup(func() { l.Close() })
	resp := map[string][][]string{
		"/system/resource/print":              {{"=cpu-load=17", "=total-memory=1000", "=free-memory=250", "=uptime=1w2d3h4m5s", "=version=7.16", "=board-name=RB760iGS"}},
		"/interface/print":                    {{"=.id=*1", "=name=ether1", "=type=ether", "=running=true", "=disabled=false", "=rx-byte=1000", "=tx-byte=500"}, {"=.id=*2", "=name=<ovpn-ana>", "=type=ovpn-in", "=running=true", "=disabled=false", "=rx-byte=77", "=tx-byte=8"}},
		"/ppp/active/print":                   {{"=name=ana", "=service=ovpn", "=caller-id=200.1.2.3", "=address=10.8.0.2", "=uptime=1h5m"}, {"=name=beto", "=service=l2tp", "=caller-id=200.1.2.4", "=address=10.9.0.2", "=uptime=5m"}, {"=name=x", "=service=pppoe", "=uptime=1m"}},
		"/interface/ovpn-server/server/print": {{"=enabled=true", "=port=1194"}},
		"/interface/ovpn-client/print":        {{"=name=ovpn-matriz", "=connect-to=198.51.100.1", "=running=false", "=disabled=false"}, {"=name=velho", "=disabled=true"}},
		"/ip/dhcp-server/lease/print":         {{"=address=192.168.0.10", "=mac-address=AA:BB:CC:00:11:22", "=host-name=PC=1", "=status=bound"}},
		"/interface/wireguard/peers/print":    {{"=interface=wg1", "=comment=Loja 2", "=last-handshake=1m5s", "=rx=10", "=tx=20"}},
		"/log/print":                          {{"=.id=*A", "=time=10:00", "=topics=system", "=message=login failure for user root from 203.0.113.9 via ssh"}},
	}
	go func() {
		for {
			c, err := l.Accept()
			if err != nil {
				return
			}
			go func() {
				defer c.Close()
				r := bufio.NewReader(c)
				for {
					var s []string
					for {
						p, err := lerPalavra(r)
						if err != nil {
							return
						}
						if p == "" {
							break
						}
						s = append(s, p)
					}
					diz := func(p ...string) {
						for _, x := range append(p, "") {
							_ = escreverPalavra(c, x)
						}
					}
					*log = append(*log, strings.Join(s, " "))
					if s[0] == "/login" && s[2] != "=password=certa" {
						diz("!trap", "=message=invalid user name or password")
					}
					for _, x := range resp[s[0]] {
						if len(s) > 1 && strings.HasPrefix(s[1], "?name=") && !slices.Contains(x, "="+s[1][1:]) {
							continue
						}
						diz(append([]string{"!re"}, x...)...)
					}
					diz("!done")
				}
			}()
		}
	}()
	_, p, _ := net.SplitHostPort(l.Addr().String())
	n, _ := strconv.Atoi(p)
	return Alvo{ID: 1, IP: "127.0.0.1", Integracao: "routeros", IntPorta: n, Usuario: "monitor", Senha: "certa"}
}

func TestRouterOS(t *testing.T) {
	var log []string
	a := mikrotikFalso(t, &log)
	d, _, ev, err := coletarRouterOS(a)
	if err != nil {
		t.Fatal(err)
	}
	if *d.CPU != 17 || *d.Memoria != 75 || d.LigadoHa != 788645 || d.Interfaces[0].Rx != 1000 || !d.Interfaces[0].Ativa || d.DHCP[0].Nome != "PC=1" || *d.Peers[0].HandshakeHa != 65 || d.Peers[0].Nome != "Loja 2" || len(d.Logs) != 1 {
		t.Errorf("%+v", d)
	}
	if len(ev) != 0 {
		t.Error("histórico antigo não deve virar evento")
	}
	estado.guardarLog(1, 5)
	if _, _, ev, _ = coletarRouterOS(a); len(ev) != 1 || ev[0].IP != "203.0.113.9" || ev[0].Usuario != "root" {
		t.Errorf("%+v", ev)
	}
	if err := acaoRouterOS(a, "mikrotik_desligar_interface", map[string]string{"interface": "ether1"}); err != nil {
		t.Error(err)
	}
	if u := log[len(log)-1]; u != "/interface/disable =.id=*1" {
		t.Error(u)
	}
	k := strings.Repeat("A", 43) + "="
	if err := acaoRouterOS(a, "mikrotik_criar_peer", map[string]string{"interface": "wg1", "chave": k, "endereco": "10.9.0.5/32", "nome": "Note"}); err != nil {
		t.Error(err)
	}
	if u := log[len(log)-1]; u != "/interface/wireguard/peers/add =interface=wg1 =public-key="+k+" =allowed-address=10.9.0.5/32 =comment=Note" {
		t.Error(u)
	}
	if err := acaoRouterOS(a, "mikrotik_criar_peer", map[string]string{"interface": "wg1", "chave": "x", "endereco": "10.9.0.5/32"}); err == nil {
		t.Error("chave inválida")
	}
	if err := acaoRouterOS(a, "mikrotik_remover_peer", map[string]string{"chave": k}); err == nil {
		t.Error("peer de outra chave não pode ser removido")
	}
	a.Senha = "errada"
	if _, _, _, err := coletarRouterOS(a); err == nil || !strings.Contains(err.Error(), "recusados") {
		t.Error(err)
	}
}

func alvoDe(t *testing.T, u string) Alvo {
	x, _ := url.Parse(u)
	p, _ := strconv.Atoi(x.Port())
	return Alvo{ID: 7, IP: x.Hostname(), IntPorta: p, Usuario: "u", Senha: "s"}
}

func TestOPNsenseECertificadoFixado(t *testing.T) {
	pedidos := 0
	s := httptest.NewTLSServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		pedidos++
		if u, p, _ := r.BasicAuth(); u != "u" || p != "s" {
			w.WriteHeader(401)
			return
		}
		fmt.Fprint(w, map[string]string{
			"/api/diagnostics/system/system_resources": `{"memory":{"total":"1000","used":400}}`,
			"/api/diagnostics/system/system_time":      `{"uptime":"3 days, 04:05:06"}`,
			"/api/diagnostics/cpu_usage/stream":        "event: message\ndata: {\"total\":23,\"user\":1}\n\n",
			"/api/diagnostics/traffic/interface":       `{"interfaces":{"wan":{"name":"WAN","device":"igb0","bytes received":"5000","bytes transmitted":"100"}},"time":1}`,
			"/api/core/service/search":                 `{"rows":[{"name":"unbound","description":"Unbound DNS","running":1},{"name":"ntpd","description":"","running":0}]}`,
			"/api/wireguard/service/show":              `{"rows":[{"type":"interface","if":"wg0"},{"type":"peer","name":"Filial","ifname":"wg","latest-handshake-age":30,"transfer-rx":"9"}]}`,
			"/api/diagnostics/firewall/log":            `[{"action":"block","src":"203.0.113.1","dst":"192.0.2.1","dstport":"22","protoname":"tcp","__timestamp__":"t"},{"action":"pass"}]`,
		}[r.URL.Path])
	}))
	defer s.Close()
	a := alvoDe(t, s.URL)
	a.Integracao = "opnsense"
	d, cert, _, err := coletarOPNsense(a)
	if err != nil {
		t.Fatal(err)
	}
	if *d.CPU != 23 || *d.Memoria != 40 || d.LigadoHa != 273906 || d.Interfaces[0].Rx != 5000 || len(d.Servicos) != 2 || !d.Servicos[0].Ativo || d.Servicos[1].Ativo || len(d.Peers) != 1 || *d.Peers[0].HandshakeHa != 30 || len(d.Logs) != 1 {
		t.Errorf("%+v", d)
	}
	a.Cert = cert
	if _, _, _, err := coletarOPNsense(a); err != nil {
		t.Error(err)
	}
	n := pedidos
	a.Cert = strings.Repeat("0", 64)
	if _, _, _, err := coletarOPNsense(a); err == nil || pedidos != n {
		t.Error("certificado trocado não pode receber a senha")
	}
}

func TestDigestFotoEDisco(t *testing.T) {
	s := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		h := r.Header.Get("Authorization")
		p := map[string]string{}
		for _, m := range reDigest.FindAllStringSubmatch(h, -1) {
			p[m[1]] = m[2] + m[3]
		}
		q := md5hex(md5hex("u:Login:s") + ":n1:" + p["nc"] + ":" + p["cnonce"] + ":auth:" + md5hex("GET:"+r.RequestURI))
		if h == "" || p["response"] != q {
			w.Header().Set("WWW-Authenticate", `Digest realm="Login", qop="auth", nonce="n1", opaque="o"`)
			w.WriteHeader(401)
			return
		}
		switch r.URL.Path {
		case "/cgi-bin/snapshot.cgi":
			w.Write([]byte{0xFF, 0xD8, 1, 2, 3})
		case "/cgi-bin/storageDevice.cgi":
			fmt.Fprint(w, "list.info[0].Name=/dev/sda\r\nlist.info[0].State=Success\r\nlist.info[1].State=Error\r\n")
		}
	}))
	defer s.Close()
	a := alvoDe(t, s.URL)
	a.Integracao = "dahua"
	if f, err := fotografar(a, 1); err != nil || f == "" {
		t.Error(err)
	}
	if d, err := coletarGravador(a); err != nil || d.HDOK == nil || *d.HDOK {
		t.Errorf("%+v %v", d, err)
	}
	a.Senha = "x"
	if _, err := fotografar(a, 1); err == nil {
		t.Error("senha errada")
	}
}

func TestTaxasEventosVizinhos(t *testing.T) {
	e := &memoriaAgente{contadores: map[string]contador{}, logs: map[int]uint64{}}
	t0 := time.Now()
	i := []Interface{{Nome: "wan", Rx: 1000}}
	e.taxas(1, i, t0)
	i = []Interface{{Nome: "wan", Rx: 2000}}
	if e.taxas(1, i, t0.Add(10*time.Second)); i[0].RxBps != 800 {
		t.Error(i[0].RxBps)
	}
	i = []Interface{{Nome: "wan", Rx: 5}}
	if e.taxas(1, i, t0.Add(20*time.Second)); i[0].RxBps != 0 {
		t.Error("reinício do contador")
	}
	j := juntarEventos([]Evento{{Tipo: "a", IP: "1"}, {Tipo: "a", IP: "1", Quantidade: 3}, {Tipo: "b"}})
	if len(j) != 2 || j[0].Quantidade != 4 {
		t.Errorf("%+v", j)
	}
	v := lerVizinhos("Interface: 192.168.0.2 --- 0x5\n  192.168.0.1   aa-bb-cc-00-11-22   dinâmico\n  224.0.0.22  01-00-5e-00-00-16 estático\n10.0.0.9 0x1 0x2 de:ad:be:ef:00:01 * eth0")
	if len(v) != 2 || v[0].MAC != "aa:bb:cc:00:11:22" {
		t.Errorf("%+v", v)
	}
}

func TestAssinaturaEVersoes(t *testing.T) {
	pub, priv, _ := ed25519.GenerateKey(nil)
	h := sha256.Sum256([]byte("x"))
	at := Atualizacao{Versao: "1.2.0", SHA256: hex.EncodeToString(h[:])}
	at.Assinatura = base64.StdEncoding.EncodeToString(ed25519.Sign(priv, textoAssinado("1.2.0", "linux-amd64", at.SHA256)))
	k := hex.EncodeToString(pub)
	if !conferirAssinatura(at, "linux-amd64", k) || conferirAssinatura(at, "windows-amd64", k) || conferirAssinatura(at, "linux-amd64", "") {
		t.Error("assinatura")
	}
	at.Versao = "9.0.0"
	if conferirAssinatura(at, "linux-amd64", k) {
		t.Error("versão alterada")
	}
	if !maisNova("1.10.0", "1.9.9") || maisNova("1.0.0", "1.0.0") || maisNova("0.9.0", "1.0.0") || maisNova("x", "1.0.0") {
		t.Error("comparação")
	}
}

func TestComandoForaDaLista(t *testing.T) {
	if r := executarComando(Comando{Tipo: "shell"}, nil); r.OK {
		t.Error("não permitido")
	}
}

func TestReiniciarSoServicoVigiado(t *testing.T) {
	if r := executarComando(Comando{Tipo: "servico_reiniciar", Parametros: map[string]string{"servico": "ssh"}}, []string{"nginx"}); r.OK || !strings.Contains(r.Texto, "fora da lista") {
		t.Error(r.Texto)
	}
}

func TestBloqueiosDoFirewall(t *testing.T) {
	l := []map[string]any{}
	for i := range 30 {
		l = append(l, map[string]any{"action": "block", "src": "192.168.0.50", "dstport": strconv.Itoa(i + 1), "__digest__": fmt.Sprint("d", i)})
	}
	if ev := analisarBloqueios(99, l); len(ev) != 0 {
		t.Error("primeira leitura não gera evento")
	}
	novo := append([]map[string]any{}, l...)
	for i := range novo {
		novo[i] = map[string]any{"action": "block", "src": "192.168.0.50", "dstport": strconv.Itoa(i + 1), "__digest__": fmt.Sprint("e", i)}
	}
	ev := analisarBloqueios(99, append(novo, l...))
	if len(ev) != 1 || ev[0].Tipo != "varredura" || ev[0].Quantidade != 30 {
		t.Errorf("%+v", ev)
	}
	if ev := analisarBloqueios(99, append(novo, l...)); len(ev) != 0 {
		t.Error("não repetir")
	}
}

func TestCanaisDahua(t *testing.T) {
	c := canaisDahua("states[0].channel=0\r\nstates[0].connectionState=Connected\r\nstates[1].channel=1\r\nstates[1].connectionState=Disconnected\r\nstates[2].channel=2\r\nstates[2].connectionState=Empty\r\n", "channels[0]=3\r\n")
	if len(c) != 3 || !c[0].OK || c[1].OK || c[1].Numero != 2 || c[2].Numero != 4 || c[2].OK {
		t.Errorf("%+v", c)
	}
	h := canaisHik(`<InputProxyChannelStatusList><InputProxyChannelStatus><id>1</id><sourceInputPortDescriptor/><online>true</online></InputProxyChannelStatus><InputProxyChannelStatus><id>2</id><online>false</online></InputProxyChannelStatus></InputProxyChannelStatusList>`)
	if len(h) != 2 || !h[0].OK || h[1].OK {
		t.Errorf("%+v", h)
	}
}

func TestBackupSSH(t *testing.T) {
	_, priv, _ := ed25519.GenerateKey(nil)
	sig, _ := ssh.NewSignerFromKey(priv)
	cfg := &ssh.ServerConfig{PasswordCallback: func(c ssh.ConnMetadata, p []byte) (*ssh.Permissions, error) {
		if string(p) == "certa" {
			return nil, nil
		}
		return nil, fmt.Errorf("não")
	}}
	cfg.AddHostKey(sig)
	l, _ := net.Listen("tcp", "127.0.0.1:0")
	defer l.Close()
	go func() {
		for {
			c, err := l.Accept()
			if err != nil {
				return
			}
			go func() {
				_, chs, rs, err := ssh.NewServerConn(c, cfg)
				if err != nil {
					return
				}
				go ssh.DiscardRequests(rs)
				for n := range chs {
					ch, rq, _ := n.Accept()
					go func() {
						for r := range rq {
							_ = r.Reply(true, nil)
							if r.Type == "exec" {
								fmt.Fprintf(ch, "# 2026-12-30 by RouterOS 7\r\n/interface bridge\r\nadd name=lan\r\n%s", strings.Repeat("#", 60))
								_, _ = ch.SendRequest("exit-status", false, []byte{0, 0, 0, 0})
								ch.Close()
							}
						}
					}()
				}
			}()
		}
	}()
	p := l.Addr().(*net.TCPAddr).Port
	a := Alvo{IP: "127.0.0.1", SSHPorta: p, Integracao: "routeros", Usuario: "m", Senha: "certa"}
	b, cert, err := copiarConfiguracao(a)
	if err != nil || cert == "" {
		t.Fatal(err)
	}
	x, _ := base64.StdEncoding.DecodeString(b)
	if s := string(x); !strings.Contains(s, "add name=lan") || strings.Contains(s, "2026-12-30") {
		t.Error(s)
	}
	a.CertSSH = strings.Repeat("0", 64)
	if _, _, err := copiarConfiguracao(a); err == nil {
		t.Error("chave SSH trocada")
	}
}
