package main

import (
	"context"
	"crypto/sha256"
	"encoding/base64"
	"encoding/hex"
	"errors"
	"fmt"
	"io"
	"net"
	"net/http"
	"net/url"
	"regexp"
	"strconv"
	"strings"
	"time"

	"golang.org/x/crypto/ssh"
)

// ---------- Cópia da configuração ----------

var reDataExport = regexp.MustCompile(`(?m)^# .*by RouterOS.*\r?\n`)

func copiarConfiguracao(a Alvo) (string, string, error) {
	var b []byte
	var err error
	digital := ""
	switch a.Integracao {
	case "routeros":
		b, digital, err = exportarMikroTik(a)
	case "opnsense":
		b, err = baixarOPNsense(a)
	case "pfsense":
		b, digital, err = copiarPFSense(a)
	default:
		err = errors.New("este equipamento não tem cópia de configuração")
	}
	if err != nil {
		return "", digital, err
	}
	if len(b) < 50 {
		return "", digital, errors.New("a configuração veio vazia; confira as permissões do usuário")
	}
	return base64.StdEncoding.EncodeToString(b), digital, nil
}

// A API do RouterOS não tem /export; por isso usa SSH. As senhas saem ocultas no export.
func exportarMikroTik(a Alvo) ([]byte, string, error) {
	porta := a.SSHPorta
	if porta == 0 {
		porta = 22
	}
	digital := ""
	c, err := ssh.Dial("tcp", net.JoinHostPort(a.IP, strconv.Itoa(porta)), &ssh.ClientConfig{
		User: a.Usuario, Auth: []ssh.AuthMethod{ssh.Password(a.Senha)}, Timeout: 8 * time.Second,
		HostKeyCallback: func(_ string, _ net.Addr, k ssh.PublicKey) error {
			h := sha256.Sum256(k.Marshal())
			digital = hex.EncodeToString(h[:])
			if a.CertSSH != "" && !strings.EqualFold(a.CertSSH, digital) {
				return errors.New("a chave SSH do equipamento mudou; confira e libere no painel")
			}
			return nil
		},
	})
	if err != nil {
		return nil, digital, fmt.Errorf("SSH: %w", err)
	}
	defer c.Close()
	t := time.AfterFunc(90*time.Second, func() { c.Close() })
	defer t.Stop()
	s, err := c.NewSession()
	if err != nil {
		return nil, digital, err
	}
	defer s.Close()
	p, err := s.StdoutPipe()
	if err != nil {
		return nil, digital, err
	}
	if err := s.Start("/export"); err != nil {
		return nil, digital, err
	}
	b, err := io.ReadAll(io.LimitReader(p, 5<<20))
	// A primeira linha traz a data e mudaria a cada cópia.
	return reDataExport.ReplaceAll(b, nil), digital, err
}

func clienteOPNsense(a Alvo) (*opnsense, *http.Transport) {
	porta := a.IntPorta
	if porta == 0 {
		porta = 443
	}
	d := ""
	tr := &http.Transport{TLSClientConfig: tlsFixado(a.Cert, &d)}
	return &opnsense{"https://" + net.JoinHostPort(a.IP, strconv.Itoa(porta)), a, &http.Client{Transport: tr, CheckRedirect: func(*http.Request, []*http.Request) error { return http.ErrUseLastResponse }}}, tr
}

func baixarOPNsense(a Alvo) ([]byte, error) {
	o, tr := clienteOPNsense(a)
	defer tr.CloseIdleConnections()
	ctx, f := context.WithTimeout(context.Background(), time.Minute)
	defer f()
	r, err := o.pedir(ctx, "GET", "/api/core/backup/download/this", "")
	if err != nil {
		return nil, err
	}
	defer r.Body.Close()
	return io.ReadAll(io.LimitReader(r.Body, 5<<20))
}

var reIDServico = regexp.MustCompile(`^[A-Za-z0-9_.-]+(/[A-Za-z0-9_.-]+)?$`)

func acaoOPNsense(a Alvo, tipo, servico string) error {
	o, tr := clienteOPNsense(a)
	defer tr.CloseIdleConnections()
	rota := "/api/core/system/reboot"
	if tipo == "opnsense_reiniciar_servico" {
		if !reIDServico.MatchString(servico) || strings.Contains(servico, "..") {
			return errors.New("serviço inválido")
		}
		rota = "/api/core/service/restart/" + servico
	}
	var r map[string]any
	if err := o.ler("POST", rota, "{}", &r); err != nil {
		return err
	}
	if x := texto(r["result"]); x == "failed" {
		return errors.New("o OPNsense recusou o pedido")
	}
	return nil
}

// ---------- Análise dos bloqueios ----------

// Olha só as linhas novas desde a última leitura e destaca quem insiste ou varre portas.
func analisarBloqueios(id int, linhas []map[string]any) []Evento {
	if len(linhas) == 0 {
		return nil
	}
	estado.Lock()
	ultimo := estado.digests[id]
	estado.digests[id] = texto(linhas[0]["__digest__"])
	estado.Unlock()
	if ultimo == "" {
		return nil
	}
	total, portas := map[string]int{}, map[string]map[string]bool{}
	for _, l := range linhas {
		if texto(l["__digest__"]) == ultimo {
			break
		}
		ip := texto(l["src"])
		if texto(l["action"]) != "block" || net.ParseIP(ip) == nil {
			continue
		}
		total[ip]++
		if portas[ip] == nil {
			portas[ip] = map[string]bool{}
		}
		portas[ip][texto(l["dstport"])] = true
	}
	r := []Evento{}
	for ip, n := range total {
		if len(portas[ip]) >= 15 {
			r = append(r, Evento{Tipo: "varredura", IP: ip, Detalhe: fmt.Sprintf("%d portas diferentes", len(portas[ip])), Quantidade: n, Dispositivo: id})
		} else if n >= 30 {
			r = append(r, Evento{Tipo: "bloqueio", IP: ip, Detalhe: "Bloqueado pelo firewall", Quantidade: n, Dispositivo: id})
		}
	}
	return r
}

// ---------- Canais dos gravadores ----------

var reEstado = regexp.MustCompile(`states\[(\d+)\]\.(channel|connectionState)=(\w+)`)
var rePerdaVideo = regexp.MustCompile(`channels\[\d+\]=(\d+)`)

// Câmeras IP vêm no estado de conexão; as analógicas, na lista de perda de vídeo.
func canaisDahua(estados, perda string) []Canal {
	num0, con := map[string]int{}, map[string]string{}
	ordem := []string{}
	for _, m := range reEstado.FindAllStringSubmatch(estados, -1) {
		if m[2] == "channel" {
			n, err := strconv.Atoi(m[3])
			if err != nil {
				continue
			}
			num0[m[1]] = n
			ordem = append(ordem, m[1])
		} else {
			con[m[1]] = m[3]
		}
	}
	r := []Canal{}
	pos := map[int]int{}
	for _, k := range ordem {
		if con[k] == "" || con[k] == "Empty" || len(r) >= 256 {
			continue
		}
		pos[num0[k]] = len(r)
		r = append(r, Canal{Numero: num0[k] + 1, OK: con[k] == "Connected"})
	}
	for _, m := range rePerdaVideo.FindAllStringSubmatch(perda, -1) {
		n, _ := strconv.Atoi(m[1])
		if i, ok := pos[n]; ok {
			r[i].OK = false
		} else if len(r) < 256 {
			r = append(r, Canal{Numero: n + 1})
		}
	}
	return r
}

var reCanalHik = regexp.MustCompile(`(?s)<InputProxyChannelStatus[ >].*?</InputProxyChannelStatus>`)
var reIDHik = regexp.MustCompile(`<id>(\d+)</id>`)

func canaisHik(x string) []Canal {
	r := []Canal{}
	for _, b := range reCanalHik.FindAllString(x, 256) {
		if m := reIDHik.FindStringSubmatch(b); m != nil {
			n, _ := strconv.Atoi(m[1])
			r = append(r, Canal{Numero: n, OK: strings.Contains(b, "<online>true</online>")})
		}
	}
	return r
}

// Modelos sem estes recursos devolvem erro; a lista fica vazia e nada é alertado.
func lerCanais(a Alvo) []Canal {
	if a.Integracao == "hikvision" {
		b, _, err := getDigest(a, "/ISAPI/ContentMgmt/InputProxy/channels/status", 1<<20)
		if err != nil {
			return nil
		}
		return canaisHik(string(b))
	}
	e, _, e1 := getDigest(a, "/cgi-bin/LogicDeviceManager.cgi?action=getCameraState&uniqueChannels[0]=-1", 1<<20)
	p, _, e2 := getDigest(a, "/cgi-bin/eventManager.cgi?action=getEventIndexes&code=VideoLoss", 1<<16)
	if e1 != nil {
		e = nil
	}
	if e2 != nil {
		p = nil
	}
	r := canaisDahua(string(e), string(p))
	estado.Lock()
	g := estado.gravacao[a.ID]
	estado.Unlock()
	if time.Since(g.em) > time.Hour {
		g = gravacaoLida{time.Now(), map[int]bool{}}
		for i := range r {
			if i >= 32 {
				break
			}
			if v, err := gravouDahua(a, r[i].Numero); err == nil {
				g.canais[r[i].Numero] = v
			}
		}
		estado.Lock()
		estado.gravacao[a.ID] = g
		estado.Unlock()
	}
	for i := range r {
		if v, ok := g.canais[r[i].Numero]; ok {
			r[i].Gravando = &v
		}
	}
	return r
}

// Procura qualquer arquivo gravado nas últimas duas horas naquele canal.
func gravouDahua(a Alvo, canal int) (bool, error) {
	b, _, err := getDigest(a, "/cgi-bin/mediaFileFind.cgi?action=factory.create", 4096)
	if err != nil {
		return false, err
	}
	_, id, ok := strings.Cut(strings.TrimSpace(string(b)), "=")
	if _, err := strconv.ParseUint(id, 10, 64); !ok || err != nil {
		return false, errors.New("busca de gravação não suportada")
	}
	fim := func(ac string) { _, _, _ = getDigest(a, "/cgi-bin/mediaFileFind.cgi?action="+ac+"&object="+id, 4096) }
	defer fim("destroy")
	t := func(x time.Time) string { return url.PathEscape(x.Format("2006-01-02 15:04:05")) }
	n := time.Now()
	q := fmt.Sprintf("/cgi-bin/mediaFileFind.cgi?action=findFile&object=%s&condition.Channel=%d&condition.StartTime=%s&condition.EndTime=%s", id, canal, t(n.Add(-2*time.Hour)), t(n))
	b, _, err = getDigest(a, q, 4096)
	if err != nil {
		return false, err
	}
	defer fim("close")
	// "Error" aqui quer dizer que não há nada no período.
	if !strings.Contains(string(b), "OK") {
		return false, nil
	}
	b, _, err = getDigest(a, "/cgi-bin/mediaFileFind.cgi?action=findNextFile&object="+id+"&count=1", 1<<16)
	return err == nil && !strings.Contains(string(b), "found=0"), err
}
