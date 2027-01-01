package main

import (
	"bytes"
	"crypto/ed25519"
	"crypto/sha256"
	"encoding/base64"
	"encoding/hex"
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"net"
	"regexp"
	"strconv"
	"strings"
	"time"

	"golang.org/x/crypto/ssh"
)

// O pfSense não tem API de fábrica. A chave instalada nele só executa a leitura:
// o texto enviado aqui escolhe entre "dados", "copia" e "link NOME", nada mais.

func chavePFSense(s string) (ssh.Signer, error) {
	b64, ok := strings.CutPrefix(s, "ed25519:")
	b, err := base64.StdEncoding.DecodeString(b64)
	if !ok || err != nil || len(b) != ed25519.SeedSize {
		return nil, errors.New("chave do pfSense inválida; salve o equipamento de novo no painel")
	}
	return ssh.NewSignerFromKey(ed25519.NewKeyFromSeed(b))
}

func pedirPFSense(a Alvo, pedido string, limite int64) ([]byte, string, error) {
	k, err := chavePFSense(a.Senha)
	if err != nil {
		return nil, "", err
	}
	porta := a.IntPorta
	if porta == 0 {
		porta = 22
	}
	usuario := a.Usuario
	if usuario == "" {
		usuario = "admin"
	}
	digital := ""
	c, err := ssh.Dial("tcp", net.JoinHostPort(a.IP, strconv.Itoa(porta)), &ssh.ClientConfig{
		User: usuario, Auth: []ssh.AuthMethod{ssh.PublicKeys(k)}, Timeout: 8 * time.Second,
		HostKeyCallback: func(_ string, _ net.Addr, h ssh.PublicKey) error {
			x := sha256.Sum256(h.Marshal())
			digital = hex.EncodeToString(x[:])
			for _, e := range []string{a.Cert, a.CertSSH} {
				if e != "" && !strings.EqualFold(e, digital) {
					return errors.New("a chave SSH do equipamento mudou; confira e libere no painel")
				}
			}
			return nil
		},
	})
	if err != nil {
		if strings.Contains(err.Error(), "unable to authenticate") {
			err = errors.New("o pfSense recusou a chave: confira se ela foi colada no usuário " + usuario + " e se o IP desta máquina é o que está na linha")
		} else {
			err = fmt.Errorf("SSH do pfSense: %w", err)
		}
		return nil, digital, err
	}
	defer c.Close()
	t := time.AfterFunc(50*time.Second, func() { c.Close() })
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
	if err := s.Start(pedido); err != nil {
		return nil, digital, err
	}
	b, err := io.ReadAll(io.LimitReader(p, limite))
	if err != nil {
		return nil, digital, err
	}
	if int64(len(b)) == limite {
		return nil, digital, errors.New("resposta grande demais do pfSense")
	}
	if err := s.Wait(); err != nil {
		return nil, digital, errors.New("a leitura falhou dentro do pfSense; cole de novo a linha da chave mostrada no painel")
	}
	return b, digital, nil
}

func copiarPFSense(a Alvo) ([]byte, string, error) {
	b, d, err := pedirPFSense(a, "copia", 5<<20)
	if err == nil && !bytes.Contains(b, []byte("</pfsense>")) {
		err = errors.New("a cópia veio incompleta")
	}
	return b, d, err
}

type respostaPFSense struct {
	Versao     string   `json:"versao"`
	Modelo     string   `json:"modelo"`
	CPU        *float64 `json:"cpu"`
	Memoria    *float64 `json:"memoria"`
	Disco      *float64 `json:"disco"`
	LigadoHa   int64    `json:"ligado_ha"`
	Agora      int64    `json:"agora"`
	Interfaces []struct {
		Nome, Tipo string
		Ativa      bool
		Rx, Tx     float64
	} `json:"interfaces"`
	Gateways []struct {
		Nome, IP, Estado, Detalhe string
		MS, Perda                 float64
		SemMonitor                bool `json:"sem_monitor"`
	} `json:"gateways"`
	Links        []Link    `json:"links"`
	RegrasGW     int       `json:"regras_gw"`
	Servicos     []Servico `json:"servicos"`
	DHCP         []Lease   `json:"dhcp"`
	Ovpn         *[]Ovpn   `json:"ovpn"`
	OvpnUsuarios []struct {
		OvpnUsuario
		Rx float64 `json:"rx"`
		Tx float64 `json:"tx"`
	} `json:"ovpn_usuarios"`
	Certificados []struct {
		Nome  string
		Vence int64
	} `json:"certificados"`
	Peers []struct {
		Nome, Interface, Chave, Endpoint string
		Handshake                        int64
		Rx, Tx                           float64
	} `json:"peers"`
	Logs []string `json:"logs"`
}

func coletarPFSense(a Alvo) (*Dados, string, []Evento, error) {
	b, digital, err := pedirPFSense(a, "dados", 4<<20)
	if err != nil {
		return nil, digital, nil, err
	}
	_, j, ok := bytes.Cut(b, []byte("SJ1"))
	var r respostaPFSense
	if !ok || json.Unmarshal(j, &r) != nil {
		return nil, digital, nil, errors.New("o pfSense respondeu algo inesperado; cole de novo a linha da chave mostrada no painel")
	}
	d := &Dados{CPU: r.CPU, Memoria: r.Memoria, Disco: r.Disco, LigadoHa: r.LigadoHa, Versao: cortar("pfSense "+r.Versao, 100), Modelo: cortar(r.Modelo, 100)}
	for _, i := range r.Interfaces {
		d.Interfaces = append(d.Interfaces, Interface{Nome: cortar(i.Nome, 100), Tipo: cortar(i.Tipo, 40), Ativa: i.Ativa, Rx: uint64(max(i.Rx, 0)), Tx: uint64(max(i.Tx, 0))})
	}
	for _, g := range r.Gateways {
		d.Gateways = append(d.Gateways, novoGateway(g.Nome, g.IP, g.Estado+" "+g.Detalhe, g.MS, g.Perda, g.SemMonitor))
	}
	for _, l := range r.Links {
		l.Nome, l.ID, l.Gateway = cortar(l.Nome, 100), cortar(l.ID, 60), cortar(l.Gateway, 60)
		d.Links = append(d.Links, l)
	}
	d.RegrasGW = r.RegrasGW
	for _, s := range r.Servicos {
		d.Servicos = append(d.Servicos, Servico{Nome: cortar(s.Nome, 100), Ativo: s.Ativo})
	}
	for _, l := range r.DHCP {
		d.DHCP = append(d.DHCP, Lease{cortar(l.IP, 45), strings.ToLower(cortar(l.MAC, 20)), cortar(l.Nome, 100), cortar(l.Estado, 20)})
	}
	if r.Ovpn != nil {
		d.OvpnLido = true
		for _, t := range *r.Ovpn {
			t.IP = soIP(t.IP)
			d.Ovpn = append(d.Ovpn, t)
		}
		for _, u := range r.OvpnUsuarios {
			x := u.OvpnUsuario
			x.IP, x.Tipo, x.Rx, x.Tx = soIP(x.IP), "OpenVPN", uint64(max(u.Rx, 0)), uint64(max(u.Tx, 0))
			d.OvpnUsuarios = append(d.OvpnUsuarios, x)
		}
	}
	agora := r.Agora
	if agora == 0 {
		agora = time.Now().Unix()
	}
	for _, c := range r.Certificados {
		d.Certificados = append(d.Certificados, Certificado{cortar(c.Nome, 100), int((c.Vence - agora) / 86400)})
	}
	for _, p := range r.Peers {
		x := Peer{Nome: cortar(p.Nome, 100), Interface: cortar(p.Interface, 60), Chave: cortar(p.Chave, 60), Endpoint: cortar(p.Endpoint, 60), Rx: uint64(max(p.Rx, 0)), Tx: uint64(max(p.Tx, 0))}
		if p.Handshake > 0 {
			v := max(agora-p.Handshake, 0)
			x.HandshakeHa = &v
		}
		d.Peers = append(d.Peers, x)
	}
	for _, l := range r.Logs[max(0, len(r.Logs)-60):] {
		d.Logs = append(d.Logs, cortar(l, 300))
	}
	return d, digital, juntarEventos(falhasPFSense(a.ID, r.Logs)), nil
}

var reFalhaPF = regexp.MustCompile(`authentication error for user '([^']*)' from:? ([0-9a-fA-F.:]+)|Failed \S+ for (?:invalid user )?(\S*) from ([0-9a-fA-F.:]+)`)

// Só as linhas novas desde a última leitura.
func falhasPFSense(id int, l []string) []Evento {
	if len(l) == 0 {
		return nil
	}
	estado.Lock()
	ultimo := estado.digests[id]
	estado.digests[id] = l[len(l)-1]
	estado.Unlock()
	if ultimo == "" {
		return nil
	}
	var ev []Evento
	for i := len(l) - 1; i >= 0 && l[i] != ultimo; i-- {
		if m := reFalhaPF.FindStringSubmatch(l[i]); m != nil {
			ev = append(ev, Evento{Tipo: "login_falha", Usuario: cortar(m[1]+m[3], 100), IP: cortar(m[2]+m[4], 45), Detalhe: "pfSense", Quantidade: 1, Dispositivo: id})
		}
	}
	return ev
}
