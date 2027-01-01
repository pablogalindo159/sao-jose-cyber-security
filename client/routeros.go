package main

import (
	"bufio"
	"crypto/tls"
	"errors"
	"fmt"
	"io"
	"net"
	"net/netip"
	"regexp"
	"strconv"
	"strings"
	"time"
)

// Cliente da API nativa do RouterOS (6.43 ou mais novo, incluindo 7).
type routeros struct {
	c net.Conn
	r *bufio.Reader
}

func escreverPalavra(w io.Writer, s string) error {
	n := len(s)
	var h []byte
	switch {
	case n < 0x80:
		h = []byte{byte(n)}
	case n < 0x4000:
		h = []byte{byte(n>>8) | 0x80, byte(n)}
	case n < 0x200000:
		h = []byte{byte(n>>16) | 0xC0, byte(n >> 8), byte(n)}
	default:
		return errors.New("palavra grande demais")
	}
	_, err := w.Write(append(h, s...))
	return err
}

func lerPalavra(r *bufio.Reader) (string, error) {
	b, err := r.ReadByte()
	if err != nil {
		return "", err
	}
	n, extra := int(b), 0
	switch {
	case b&0x80 == 0:
	case b&0xC0 == 0x80:
		n, extra = int(b&0x3F), 1
	case b&0xE0 == 0xC0:
		n, extra = int(b&0x1F), 2
	case b&0xF0 == 0xE0:
		n, extra = int(b&0x0F), 3
	default:
		n, extra = 0, 4
	}
	for ; extra > 0; extra-- {
		if b, err = r.ReadByte(); err != nil {
			return "", err
		}
		n = n<<8 | int(b)
	}
	if n > 1<<20 {
		return "", errors.New("resposta grande demais")
	}
	p := make([]byte, n)
	_, err = io.ReadFull(r, p)
	return string(p), err
}

func (m *routeros) executar(palavras ...string) ([]map[string]string, error) {
	_ = m.c.SetDeadline(time.Now().Add(15 * time.Second))
	w := bufio.NewWriter(m.c)
	for _, p := range append(palavras, "") {
		if err := escreverPalavra(w, p); err != nil {
			return nil, err
		}
	}
	if err := w.Flush(); err != nil {
		return nil, err
	}
	var linhas []map[string]string
	var erro error
	for {
		tipo, attr := "", map[string]string{}
		for {
			p, err := lerPalavra(m.r)
			if err != nil {
				return linhas, err
			}
			if p == "" {
				break
			}
			if tipo == "" {
				tipo = p
			} else if strings.HasPrefix(p, "=") {
				k, v, _ := strings.Cut(p[1:], "=")
				attr[k] = v
			}
		}
		switch tipo {
		case "!re":
			if len(linhas) < 20000 {
				linhas = append(linhas, attr)
			}
		case "!trap":
			erro = errors.New(attr["message"])
		case "!done":
			return linhas, erro
		case "!fatal":
			return linhas, errors.New("conexão encerrada pelo roteador")
		}
	}
}

func abrirRouterOS(a Alvo) (*routeros, string, error) {
	porta := a.IntPorta
	if porta == 0 {
		porta = 8728
		if a.TLS {
			porta = 8729
		}
	}
	end := net.JoinHostPort(a.IP, strconv.Itoa(porta))
	d := &net.Dialer{Timeout: 5 * time.Second}
	var c net.Conn
	var err error
	digital := ""
	if a.TLS {
		c, err = tls.DialWithDialer(d, "tcp", end, tlsFixado(a.Cert, &digital))
	} else {
		c, err = d.Dial("tcp", end)
	}
	if err != nil {
		return nil, digital, fmt.Errorf("API do MikroTik sem resposta: %w", err)
	}
	m := &routeros{c, bufio.NewReader(c)}
	if _, err := m.executar("/login", "=name="+a.Usuario, "=password="+a.Senha); err != nil {
		c.Close()
		return nil, digital, errors.New("usuário ou senha do MikroTik recusados")
	}
	return m, digital, nil
}

var reChaveWG = regexp.MustCompile(`^[A-Za-z0-9+/]{43}=$`)

var reDuracao = regexp.MustCompile(`(\d+)(w|d|h|m|s)`)

// Converte "1w2d3h4m5s" em segundos; também aceita só o número.
func duracaoROS(s string) int64 {
	if v, err := strconv.ParseInt(s, 10, 64); err == nil {
		return v
	}
	var t int64
	for _, p := range reDuracao.FindAllStringSubmatch(strings.ReplaceAll(s, "ms", ""), -1) {
		v, _ := strconv.ParseInt(p[1], 10, 64)
		t += v * map[string]int64{"w": 604800, "d": 86400, "h": 3600, "m": 60, "s": 1}[p[2]]
	}
	return t
}

func num(s string) uint64 { v, _ := strconv.ParseUint(s, 10, 64); return v }

var reLoginROS = regexp.MustCompile(`login failure for user (.*) from ([0-9a-fA-F.:]+)`)

func coletarRouterOS(a Alvo) (*Dados, string, []Evento, error) {
	m, digital, err := abrirRouterOS(a)
	if err != nil {
		return nil, digital, nil, err
	}
	defer m.c.Close()
	d := &Dados{}
	res, err := m.executar("/system/resource/print")
	if err != nil {
		return nil, digital, nil, err
	}
	if len(res) > 0 {
		r := res[0]
		cpu := float64(num(r["cpu-load"]))
		d.CPU = &cpu
		if t := float64(num(r["total-memory"])); t > 0 {
			v := pct(t-float64(num(r["free-memory"])), t)
			d.Memoria = &v
		}
		if t := float64(num(r["total-hdd-space"])); t > 0 {
			v := pct(t-float64(num(r["free-hdd-space"])), t)
			d.Disco = &v
		}
		d.LigadoHa = duracaoROS(r["uptime"])
		d.Versao = cortar("RouterOS "+r["version"], 100)
		d.Modelo = cortar(r["board-name"], 100)
	}
	ifs, err := m.executar("/interface/print")
	if err != nil {
		return nil, digital, nil, err
	}
	for _, i := range ifs {
		d.Interfaces = append(d.Interfaces, Interface{Nome: cortar(i["name"], 100), Tipo: cortar(i["type"], 40), Ativa: i["running"] == "true", Desligada: i["disabled"] == "true", Rx: num(i["rx-byte"]), Tx: num(i["tx-byte"])})
	}
	// Itens abaixo podem não existir na versão ou não ser permitidos ao usuário: seguem vazios.
	if l, err := m.executar("/ip/dhcp-server/lease/print"); err == nil {
		for _, x := range l {
			d.DHCP = append(d.DHCP, Lease{IP: cortar(x["address"], 45), MAC: strings.ToLower(cortar(x["mac-address"], 20)), Nome: cortar(x["host-name"], 100), Estado: cortar(x["status"], 20)})
		}
	}
	if l, err := m.executar("/interface/wireguard/peers/print"); err == nil {
		for _, x := range l {
			nome := x["name"]
			if x["comment"] != "" {
				nome = x["comment"]
			}
			if nome == "" {
				nome = x["allowed-address"]
			}
			p := Peer{Nome: cortar(nome, 100), Chave: cortar(x["public-key"], 60), Interface: cortar(x["interface"], 60), Endpoint: cortar(x["current-endpoint-address"], 60), Rx: num(x["rx"]), Tx: num(x["tx"])}
			if h := x["last-handshake"]; h != "" {
				v := duracaoROS(h)
				p.HandshakeHa = &v
			}
			d.Peers = append(d.Peers, p)
		}
	}
	if l, err := m.executar("/interface/wireguard/print"); err == nil {
		for _, x := range l {
			d.Tuneis = append(d.Tuneis, Tunel{cortar(x["name"], 60), cortar(x["public-key"], 60), int(num(x["listen-port"]))})
		}
	}
	vpnRouterOS(m, ifs, d)
	lerLinksROS(m, d)
	var ev []Evento
	if l, err := m.executar("/log/print", "=.proplist=.id,time,topics,message"); err == nil {
		visto := estado.ultimoLog(a.ID)
		maior := visto
		for _, x := range l {
			id, _ := strconv.ParseUint(strings.TrimPrefix(x[".id"], "*"), 16, 64)
			// Na primeira leitura o histórico antigo não vira evento novo.
			if visto != 0 && id > visto {
				if f := reLoginROS.FindStringSubmatch(x["message"]); f != nil {
					ev = append(ev, Evento{Tipo: "login_falha", Usuario: cortar(f[1], 100), IP: cortar(f[2], 45), Detalhe: "MikroTik", Quantidade: 1, Dispositivo: a.ID})
				}
			}
			maior = max(maior, id)
		}
		estado.guardarLog(a.ID, max(maior, 1))
		for _, x := range l[max(0, len(l)-60):] {
			d.Logs = append(d.Logs, cortar(x["time"]+" "+x["topics"]+": "+x["message"], 300))
		}
	}
	return d, digital, juntarEventos(ev), nil
}

func acaoRouterOS(a Alvo, tipo string, par map[string]string) error {
	nome := par["interface"]
	m, _, err := abrirRouterOS(a)
	if err != nil {
		return err
	}
	defer m.c.Close()
	switch tipo {
	case "mikrotik_reiniciar":
		_, err = m.executar("/system/reboot")
		// O roteador pode cair antes de responder: isso é o esperado.
		if errors.Is(err, io.EOF) {
			err = nil
		}
		return err
	case "mikrotik_ligar_interface", "mikrotik_desligar_interface":
		l, err := m.executar("/interface/print", "?name="+nome)
		if err != nil {
			return err
		}
		if len(l) != 1 || l[0][".id"] == "" {
			return errors.New("interface não encontrada")
		}
		cmd := "/interface/enable"
		if tipo == "mikrotik_desligar_interface" {
			cmd = "/interface/disable"
		}
		_, err = m.executar(cmd, "=.id="+l[0][".id"])
		return err
	case "mikrotik_criar_peer":
		if !reChaveWG.MatchString(par["chave"]) {
			return errors.New("chave inválida")
		}
		if _, err := netip.ParsePrefix(par["endereco"]); err != nil {
			return errors.New("endereço inválido")
		}
		_, err = m.executar("/interface/wireguard/peers/add", "=interface="+nome, "=public-key="+par["chave"], "=allowed-address="+par["endereco"], "=comment="+cortar(par["nome"], 60))
		return err
	case "mikrotik_remover_peer":
		l, err := m.executar("/interface/wireguard/peers/print", "?public-key="+par["chave"])
		if err != nil {
			return err
		}
		if len(l) != 1 || l[0][".id"] == "" || l[0]["public-key"] != par["chave"] {
			return errors.New("peer não encontrado")
		}
		_, err = m.executar("/interface/wireguard/peers/remove", "=.id="+l[0][".id"])
		return err
	}
	return errors.New("ação desconhecida")
}
