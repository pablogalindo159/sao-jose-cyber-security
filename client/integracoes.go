package main

import (
	"bufio"
	"context"
	"crypto/md5"
	"crypto/rand"
	"crypto/sha256"
	"crypto/tls"
	"crypto/x509"
	"encoding/base64"
	"encoding/hex"
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"net"
	"net/http"
	"regexp"
	"strconv"
	"strings"
	"sync"
	"time"

	"github.com/gosnmp/gosnmp"
)

// Formato único para qualquer equipamento: o painel não precisa saber a marca.
type Dados struct {
	CPU          *float64      `json:"cpu,omitempty"`
	Memoria      *float64      `json:"memoria,omitempty"`
	Disco        *float64      `json:"disco,omitempty"`
	LigadoHa     int64         `json:"ligado_ha,omitempty"`
	Versao       string        `json:"versao,omitempty"`
	Modelo       string        `json:"modelo,omitempty"`
	Interfaces   []Interface   `json:"interfaces,omitempty"`
	DHCP         []Lease       `json:"dhcp,omitempty"`
	Peers        []Peer        `json:"peers,omitempty"`
	Servicos     []Servico     `json:"servicos,omitempty"`
	Tuneis       []Tunel       `json:"tuneis,omitempty"`
	Canais       []Canal       `json:"canais,omitempty"`
	Logs         []string      `json:"logs,omitempty"`
	Suprimentos  []Suprimento  `json:"suprimentos,omitempty"`
	HDOK         *bool         `json:"hd_ok,omitempty"`
	Nobreak      *Nobreak      `json:"nobreak,omitempty"`
	CertDias     *int          `json:"cert_dias,omitempty"`
	CertErro     string        `json:"cert_erro,omitempty"`
	Gateways     []Gateway     `json:"gateways,omitempty"`
	Certificados []Certificado `json:"certificados,omitempty"`
	Ovpn         []Ovpn        `json:"ovpn,omitempty"`
	OvpnUsuarios []OvpnUsuario `json:"ovpn_usuarios,omitempty"`
	// Falso quando não deu para ler: o painel não encerra as conexões abertas.
	OvpnLido bool `json:"ovpn_lido,omitempty"`
	// Nulo quando não deu para ler.
	Links  []Link  `json:"links,omitempty"`
	Desvio *Desvio `json:"desvio,omitempty"`
	// Regras do firewall que escolhem o link por conta própria.
	RegrasGW int `json:"regras_gw,omitempty"`
}

type Interface struct {
	Nome      string  `json:"nome"`
	Tipo      string  `json:"tipo,omitempty"`
	Ativa     bool    `json:"ativa"`
	Desligada bool    `json:"desligada,omitempty"`
	Rx        uint64  `json:"rx"`
	Tx        uint64  `json:"tx"`
	RxBps     float64 `json:"rx_bps"`
	TxBps     float64 `json:"tx_bps"`
	// Primeira leitura: ainda não há com o que comparar.
	Nova bool `json:"nova,omitempty"`
}

type Lease struct {
	IP     string `json:"ip"`
	MAC    string `json:"mac"`
	Nome   string `json:"nome"`
	Estado string `json:"estado"`
}

type Peer struct {
	Nome        string `json:"nome"`
	Interface   string `json:"interface"`
	Endpoint    string `json:"endpoint"`
	Chave       string `json:"chave,omitempty"`
	HandshakeHa *int64 `json:"handshake_ha"`
	Rx          uint64 `json:"rx"`
	Tx          uint64 `json:"tx"`
}

// Interface WireGuard do roteador: usada para montar a configuração de um peer novo.
type Tunel struct {
	Nome  string `json:"nome"`
	Chave string `json:"chave"`
	Porta int    `json:"porta"`
}

type Canal struct {
	Numero int  `json:"numero"`
	OK     bool `json:"ok"`
	// Há gravação na última hora; nulo quando não foi possível conferir.
	Gravando *bool `json:"gravando,omitempty"`
}

type Servico struct {
	ID    string `json:"id,omitempty"`
	Nome  string `json:"nome"`
	Ativo bool   `json:"ativo"`
}

type Suprimento struct {
	Nome string `json:"nome"`
	Pct  int    `json:"pct"`
}

type Detalhe struct {
	ID    int    `json:"id"`
	Erro  string `json:"erro,omitempty"`
	Cert  string `json:"cert,omitempty"`
	Dados *Dados `json:"dados,omitempty"`
}

type memoriaAgente struct {
	sync.Mutex
	contadores map[string]contador
	logs       map[int]uint64
	digests    map[int]string
	gravacao   map[int]gravacaoLida
}

type gravacaoLida struct {
	em     time.Time
	canais map[int]bool
}

type contador struct {
	rx, tx uint64
	em     time.Time
}

var estado = &memoriaAgente{contadores: map[string]contador{}, logs: map[int]uint64{}, digests: map[int]string{}, gravacao: map[int]gravacaoLida{}}

func (e *memoriaAgente) ultimoLog(id int) uint64 { e.Lock(); defer e.Unlock(); return e.logs[id] }
func (e *memoriaAgente) guardarLog(id int, v uint64) {
	e.Lock()
	defer e.Unlock()
	e.logs[id] = v
}

// Calcula bits por segundo a partir dos contadores acumulados.
func (e *memoriaAgente) taxas(id int, ifs []Interface, agora time.Time) {
	e.Lock()
	defer e.Unlock()
	for i := range ifs {
		x := &ifs[i]
		k := strconv.Itoa(id) + "/" + x.Nome
		a, ok := e.contadores[k]
		// Contador menor que antes: equipamento reiniciou.
		if s := agora.Sub(a.em).Seconds(); ok && s > 1 && x.Rx >= a.rx && x.Tx >= a.tx {
			x.RxBps, x.TxBps = float64(int64(float64(x.Rx-a.rx)*8/s)), float64(int64(float64(x.Tx-a.tx)*8/s))
		} else {
			x.Nova = true
		}
		e.contadores[k] = contador{x.Rx, x.Tx, agora}
	}
}

// Equipamentos de rede usam certificado próprio: a impressão digital é guardada
// no primeiro contato e, se mudar, a senha não é enviada.
func tlsFixado(esperado string, digital *string) *tls.Config {
	return &tls.Config{InsecureSkipVerify: true, VerifyConnection: func(s tls.ConnectionState) error {
		h := sha256.Sum256(s.PeerCertificates[0].Raw)
		*digital = hex.EncodeToString(h[:])
		if esperado != "" && !strings.EqualFold(esperado, *digital) {
			return errors.New("o certificado do equipamento mudou; confira e libere no painel")
		}
		return nil
	}}
}

func detalhar(alvos []Alvo) ([]Detalhe, []Evento) {
	var g sync.WaitGroup
	var mu sync.Mutex
	r, ev := []Detalhe{}, []Evento{}
	vagas := make(chan struct{}, 10)
	for _, a := range alvos {
		if a.Integracao == "" {
			continue
		}
		g.Add(1)
		vagas <- struct{}{}
		go func() {
			defer func() { <-vagas; g.Done() }()
			d, c, e, err := coletarAlvo(a)
			x := Detalhe{ID: a.ID, Cert: c, Dados: d}
			if err != nil {
				x.Erro = cortar(err.Error(), 250)
			}
			if d != nil {
				if len(d.Interfaces) > 200 {
					d.Interfaces = d.Interfaces[:200]
				}
				if len(d.DHCP) > 1000 {
					d.DHCP = d.DHCP[:1000]
				}
				if len(d.Peers) > 300 {
					d.Peers = d.Peers[:300]
				}
				limitarVPN(d)
				estado.taxas(a.ID, d.Interfaces, time.Now())
			}
			mu.Lock()
			r, ev = append(r, x), append(ev, e...)
			mu.Unlock()
		}()
	}
	g.Wait()
	return r, ev
}

func coletarAlvo(a Alvo) (d *Dados, cert string, ev []Evento, err error) {
	// Uma resposta inesperada de um equipamento não pode derrubar o app.
	defer func() {
		if p := recover(); p != nil {
			d, err = nil, fmt.Errorf("resposta inesperada do equipamento")
		}
	}()
	switch a.Integracao {
	case "routeros":
		return coletarRouterOS(a)
	case "opnsense":
		return coletarOPNsense(a)
	case "pfsense":
		return coletarPFSense(a)
	case "snmp":
		d, err = coletarSNMP(a)
	case "dahua", "hikvision":
		d, err = coletarGravador(a)
	case "site":
		d, err = coletarSite(a)
	default:
		err = errors.New("integração não suportada por esta versão do app")
	}
	return
}

// ---------- OPNsense ----------

type opnsense struct {
	base string
	a    Alvo
	h    *http.Client
}

func (o *opnsense) pedir(ctx context.Context, metodo, rota, corpo string) (*http.Response, error) {
	q, err := http.NewRequestWithContext(ctx, metodo, o.base+rota, strings.NewReader(corpo))
	if err != nil {
		return nil, err
	}
	q.SetBasicAuth(o.a.Usuario, o.a.Senha)
	if corpo != "" {
		q.Header.Set("Content-Type", "application/json")
	}
	r, err := o.h.Do(q)
	if err != nil {
		return nil, err
	}
	if r.StatusCode != 200 {
		r.Body.Close()
		if r.StatusCode == 401 || r.StatusCode == 403 {
			return nil, errors.New("chave da API recusada ou sem permissão em " + rota)
		}
		return nil, fmt.Errorf("OPNsense respondeu %d em %s", r.StatusCode, rota)
	}
	return r, nil
}

func (o *opnsense) ler(metodo, rota, corpo string, v any) error {
	ctx, f := context.WithTimeout(context.Background(), 12*time.Second)
	defer f()
	r, err := o.pedir(ctx, metodo, rota, corpo)
	if err != nil {
		return err
	}
	defer r.Body.Close()
	return json.NewDecoder(io.LimitReader(r.Body, 8<<20)).Decode(v)
}

// Os números do OPNsense chegam ora como texto, ora como número.
func valor(v any) float64 {
	switch x := v.(type) {
	case float64:
		return x
	case string:
		f, _ := strconv.ParseFloat(x, 64)
		return f
	}
	return 0
}

func texto(v any) string { s, _ := v.(string); return s }

var reUptime = regexp.MustCompile(`(?:(\d+)\s*\D+?,?\s+)?(\d+):(\d+):(\d+)`)

func coletarOPNsense(a Alvo) (*Dados, string, []Evento, error) {
	digital := ""
	porta := a.IntPorta
	if porta == 0 {
		porta = 443
	}
	tr := &http.Transport{TLSClientConfig: tlsFixado(a.Cert, &digital), DisableKeepAlives: false}
	defer tr.CloseIdleConnections()
	o := &opnsense{"https://" + net.JoinHostPort(a.IP, strconv.Itoa(porta)), a, &http.Client{Transport: tr, CheckRedirect: func(*http.Request, []*http.Request) error { return http.ErrUseLastResponse }}}
	d := &Dados{}
	var mem struct {
		Memory map[string]any `json:"memory"`
	}
	if err := o.ler("GET", "/api/diagnostics/system/system_resources", "", &mem); err != nil {
		return nil, digital, nil, err
	}
	if t := valor(mem.Memory["total"]); t > 0 {
		v := pct(valor(mem.Memory["used"]), t)
		d.Memoria = &v
	}
	var tempo map[string]any
	if o.ler("GET", "/api/diagnostics/system/system_time", "", &tempo) == nil {
		if m := reUptime.FindStringSubmatch(texto(tempo["uptime"])); m != nil {
			d.LigadoHa = int64(num(m[1])*86400 + num(m[2])*3600 + num(m[3])*60 + num(m[4]))
		}
	}
	// O uso de CPU vem como fluxo contínuo; basta a primeira medida.
	ctx, f := context.WithTimeout(context.Background(), 6*time.Second)
	if r, err := o.pedir(ctx, "GET", "/api/diagnostics/cpu_usage/stream", ""); err == nil {
		for s := bufio.NewScanner(r.Body); s.Scan(); {
			if j, ok := strings.CutPrefix(s.Text(), "data:"); ok {
				var c map[string]any
				if json.Unmarshal([]byte(j), &c) == nil {
					v := pct(valor(c["total"]), 100)
					d.CPU = &v
				}
				break
			}
		}
		r.Body.Close()
	}
	f()
	var tf struct {
		Interfaces map[string]map[string]any `json:"interfaces"`
	}
	if o.ler("GET", "/api/diagnostics/traffic/interface", "", &tf) == nil {
		for k, i := range tf.Interfaces {
			n := texto(i["name"])
			if n == "" {
				n = k
			}
			d.Interfaces = append(d.Interfaces, Interface{Nome: cortar(n, 100), Tipo: cortar(texto(i["device"]), 40), Ativa: true, Rx: uint64(valor(i["bytes received"])), Tx: uint64(valor(i["bytes transmitted"]))})
		}
	}
	var sv struct{ Rows []map[string]any }
	if o.ler("POST", "/api/core/service/search", `{"current":1,"rowCount":-1,"sort":{},"searchPhrase":""}`, &sv) == nil {
		for _, s := range sv.Rows {
			n := texto(s["description"])
			if n == "" {
				n = texto(s["name"])
			}
			d.Servicos = append(d.Servicos, Servico{ID: cortar(texto(s["id"]), 100), Nome: cortar(n, 100), Ativo: valor(s["running"]) == 1 || s["running"] == true})
		}
	}
	var wg struct{ Rows []map[string]any }
	if o.ler("GET", "/api/wireguard/service/show", "", &wg) == nil {
		for _, w := range wg.Rows {
			if texto(w["type"]) != "peer" {
				continue
			}
			p := Peer{Nome: cortar(texto(w["name"]), 100), Chave: cortar(texto(w["public-key"]), 60), Interface: cortar(texto(w["ifname"]), 60), Endpoint: cortar(texto(w["endpoint"]), 60), Rx: uint64(valor(w["transfer-rx"])), Tx: uint64(valor(w["transfer-tx"]))}
			if w["latest-handshake-age"] != nil {
				v := int64(valor(w["latest-handshake-age"]))
				p.HandshakeHa = &v
			}
			d.Peers = append(d.Peers, p)
		}
	}
	vpnOPNsense(o, d)
	lerLinksOPN(o, d)
	var lg []map[string]any
	if o.ler("GET", "/api/diagnostics/firewall/log?limit=200", "", &lg) == nil {
		for _, l := range lg {
			if texto(l["action"]) == "block" && len(d.Logs) < 60 {
				d.Logs = append(d.Logs, cortar(fmt.Sprintf("%s bloqueado %s %s -> %s:%s", texto(l["__timestamp__"]), texto(l["protoname"]), texto(l["src"]), texto(l["dst"]), texto(l["dstport"])), 300))
			}
		}
	}
	return d, digital, analisarBloqueios(a.ID, lg), nil
}

// ---------- SNMP ----------

func coletarSNMP(a Alvo) (*Dados, error) {
	porta := a.IntPorta
	if porta == 0 {
		porta = 161
	}
	s := &gosnmp.GoSNMP{Target: a.IP, Port: uint16(porta), Community: a.Senha, Version: gosnmp.Version2c, Timeout: 3 * time.Second, Retries: 1, MaxOids: 40}
	if err := s.Connect(); err != nil {
		return nil, err
	}
	defer s.Conn.Close()
	r, err := s.Get([]string{".1.3.6.1.2.1.1.1.0", ".1.3.6.1.2.1.1.3.0"})
	if err != nil {
		return nil, errors.New("SNMP sem resposta; confira a comunidade e se está liberado")
	}
	d := &Dados{}
	for _, v := range r.Variables {
		if b, ok := v.Value.([]byte); ok {
			d.Modelo = cortar(string(b), 100)
		} else if v.Type == gosnmp.TimeTicks {
			d.LigadoHa = gosnmp.ToBigInt(v.Value).Int64() / 100
		}
	}
	coluna := func(oid string) map[string]gosnmp.SnmpPDU {
		m := map[string]gosnmp.SnmpPDU{}
		_ = s.BulkWalk(oid, func(p gosnmp.SnmpPDU) error {
			if len(m) >= 500 {
				return errors.New("limite")
			}
			m[strings.TrimPrefix(p.Name, oid+".")] = p
			return nil
		})
		return m
	}
	n := func(p gosnmp.SnmpPDU) uint64 { return gosnmp.ToBigInt(p.Value).Uint64() }
	t := func(p gosnmp.SnmpPDU) string { b, _ := p.Value.([]byte); return string(b) }
	nomes, rx, tx := coluna(".1.3.6.1.2.1.31.1.1.1.1"), coluna(".1.3.6.1.2.1.31.1.1.1.6"), coluna(".1.3.6.1.2.1.31.1.1.1.10")
	if len(rx) == 0 {
		nomes, rx, tx = coluna(".1.3.6.1.2.1.2.2.1.2"), coluna(".1.3.6.1.2.1.2.2.1.10"), coluna(".1.3.6.1.2.1.2.2.1.16")
	}
	est := coluna(".1.3.6.1.2.1.2.2.1.8")
	for i := 1; i < 100000 && len(d.Interfaces) < len(nomes); i++ {
		k := strconv.Itoa(i)
		if p, ok := nomes[k]; ok {
			d.Interfaces = append(d.Interfaces, Interface{Nome: cortar(t(p), 100), Ativa: est[k].Value != nil && n(est[k]) == 1, Rx: valorPDU(rx[k]), Tx: valorPDU(tx[k])})
		}
	}
	if c := coluna(".1.3.6.1.2.1.25.3.3.1.2"); len(c) > 0 {
		var soma float64
		for _, p := range c {
			soma += float64(n(p))
		}
		v := pct(soma/float64(len(c)), 100)
		d.CPU = &v
	}
	// Impressoras: nível de toner e tinta.
	if nv := coluna(".1.3.6.1.2.1.43.11.1.1.9"); len(nv) > 0 {
		mx, ds := coluna(".1.3.6.1.2.1.43.11.1.1.8"), coluna(".1.3.6.1.2.1.43.11.1.1.6")
		for k, p := range nv {
			at, to := gosnmp.ToBigInt(p.Value).Int64(), int64(0)
			if mx[k].Value != nil {
				to = gosnmp.ToBigInt(mx[k].Value).Int64()
			}
			if at >= 0 && to > 0 && len(d.Suprimentos) < 20 {
				d.Suprimentos = append(d.Suprimentos, Suprimento{cortar(t(ds[k]), 100), int(min(100, at*100/to))})
			}
		}
	}
	d.Nobreak, _ = nobreakSNMP(s)
	return d, nil
}

func valorPDU(p gosnmp.SnmpPDU) uint64 {
	if p.Value == nil {
		return 0
	}
	return gosnmp.ToBigInt(p.Value).Uint64()
}

// ---------- Sites e certificados ----------

func coletarSite(a Alvo) (*Dados, error) {
	porta := a.Porta
	if porta == 0 {
		porta = 443
	}
	c, err := tls.DialWithDialer(&net.Dialer{Timeout: 8 * time.Second}, "tcp", net.JoinHostPort(a.IP, strconv.Itoa(porta)), &tls.Config{ServerName: a.IP, InsecureSkipVerify: true})
	if err != nil {
		return nil, err
	}
	defer c.Close()
	ce := c.ConnectionState().PeerCertificates
	dias := int(time.Until(ce[0].NotAfter).Hours() / 24)
	d := &Dados{CertDias: &dias, Modelo: cortar(ce[0].Issuer.CommonName, 100)}
	pool := x509.NewCertPool()
	for _, x := range ce[1:] {
		pool.AddCert(x)
	}
	if _, err := ce[0].Verify(x509.VerifyOptions{DNSName: a.IP, Intermediates: pool}); err != nil {
		d.CertErro = cortar(err.Error(), 200)
	}
	return d, nil
}

// ---------- Gravadores e câmeras ----------

var reDigest = regexp.MustCompile(`(\w+)=(?:"([^"]*)"|([^,\s]+))`)

func md5hex(s string) string { h := md5.Sum([]byte(s)); return hex.EncodeToString(h[:]) }

// GET com autenticação Digest, usada por Intelbras, Dahua e Hikvision.
func getDigest(a Alvo, caminho string, limite int64) ([]byte, string, error) {
	porta, esq := a.IntPorta, "http"
	if a.TLS {
		esq = "https"
	}
	if porta == 0 {
		porta = map[string]int{"http": 80, "https": 443}[esq]
	}
	digital := ""
	tr := &http.Transport{TLSClientConfig: tlsFixado(a.Cert, &digital)}
	defer tr.CloseIdleConnections()
	h := &http.Client{Transport: tr, Timeout: 12 * time.Second, CheckRedirect: func(*http.Request, []*http.Request) error { return http.ErrUseLastResponse }}
	u := esq + "://" + net.JoinHostPort(a.IP, strconv.Itoa(porta)) + caminho
	r, err := h.Get(u)
	if err != nil {
		return nil, "", err
	}
	if r.StatusCode == 401 {
		_, _ = io.Copy(io.Discard, io.LimitReader(r.Body, 1<<16))
		r.Body.Close()
		des := r.Header.Get("WWW-Authenticate")
		q, _ := http.NewRequest("GET", u, nil)
		if strings.HasPrefix(strings.ToLower(des), "digest") {
			p := map[string]string{}
			for _, m := range reDigest.FindAllStringSubmatch(des, -1) {
				p[strings.ToLower(m[1])] = m[2] + m[3]
			}
			if al := strings.ToUpper(p["algorithm"]); al != "" && al != "MD5" {
				return nil, "", errors.New("autenticação não suportada: " + al)
			}
			b := make([]byte, 8)
			_, _ = rand.Read(b)
			cn := hex.EncodeToString(b)
			h1, h2 := md5hex(a.Usuario+":"+p["realm"]+":"+a.Senha), md5hex("GET:"+caminho)
			v := fmt.Sprintf(`Digest username="%s", realm="%s", nonce="%s", uri="%s"`, a.Usuario, p["realm"], p["nonce"], caminho)
			if strings.Contains(p["qop"], "auth") {
				v += fmt.Sprintf(`, qop=auth, nc=00000001, cnonce="%s", response="%s"`, cn, md5hex(h1+":"+p["nonce"]+":00000001:"+cn+":auth:"+h2))
			} else {
				v += fmt.Sprintf(`, response="%s"`, md5hex(h1+":"+p["nonce"]+":"+h2))
			}
			if p["opaque"] != "" {
				v += fmt.Sprintf(`, opaque="%s"`, p["opaque"])
			}
			q.Header.Set("Authorization", v)
		} else if a.TLS {
			q.SetBasicAuth(a.Usuario, a.Senha)
		} else {
			// Basic sem HTTPS mandaria a senha aberta pela rede.
			return nil, "", errors.New("o equipamento pede senha sem criptografia; ative Digest ou HTTPS nele")
		}
		if r, err = h.Do(q); err != nil {
			return nil, "", err
		}
	}
	defer r.Body.Close()
	if r.StatusCode == 401 {
		return nil, "", errors.New("usuário ou senha do equipamento recusados")
	}
	if r.StatusCode != 200 {
		return nil, "", fmt.Errorf("o equipamento respondeu %d", r.StatusCode)
	}
	b, err := io.ReadAll(io.LimitReader(r.Body, limite))
	return b, r.Header.Get("Content-Type"), err
}

var reHDDahua = regexp.MustCompile(`(?m)\.State=(\w+)`)
var reHDHik = regexp.MustCompile(`(?s)<hdd>.*?<status>\s*([^<]+?)\s*</status>`)

func coletarGravador(a Alvo) (*Dados, error) {
	d := &Dados{}
	var b []byte
	var err error
	var est [][]string
	if a.Integracao == "dahua" {
		b, _, err = getDigest(a, "/cgi-bin/storageDevice.cgi?action=getDeviceAllInfo", 1<<20)
		est = reHDDahua.FindAllStringSubmatch(string(b), -1)
	} else {
		b, _, err = getDigest(a, "/ISAPI/ContentMgmt/Storage", 1<<20)
		est = reHDHik.FindAllStringSubmatch(string(b), -1)
	}
	if err != nil {
		return nil, err
	}
	if len(est) > 0 {
		ok := true
		for _, e := range est {
			s := strings.ToLower(e[1])
			ok = ok && (s == "success" || s == "ok")
		}
		d.HDOK = &ok
	}
	d.Canais = lerCanais(a)
	return d, nil
}

func fotografar(a Alvo, canal int) (string, error) {
	if canal < 1 || canal > 256 {
		canal = 1
	}
	cam := fmt.Sprintf("/cgi-bin/snapshot.cgi?channel=%d", canal)
	if a.Integracao == "hikvision" {
		cam = fmt.Sprintf("/ISAPI/Streaming/channels/%d01/picture", canal)
	} else if a.Integracao != "dahua" {
		return "", errors.New("este equipamento não tem integração de imagem")
	}
	b, _, err := getDigest(a, cam, 3<<20)
	if err != nil {
		return "", err
	}
	if len(b) < 4 || b[0] != 0xFF || b[1] != 0xD8 {
		return "", errors.New("o equipamento não devolveu uma imagem")
	}
	return base64.StdEncoding.EncodeToString(b), nil
}
