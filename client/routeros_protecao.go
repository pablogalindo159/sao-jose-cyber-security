package main

import (
	"errors"
	"net/netip"
	"strings"
)

// Ações de proteção no MikroTik. Cada uma devolve o que havia antes, para voltar.

const (
	listaBloqueio = "SJ-BLOQUEIO"
	marcaProt     = "SJ-PROTECAO"
)

func (m *routeros) um(rota string, filtro ...string) (map[string]string, error) {
	l, err := m.executar(append([]string{rota + "/print"}, filtro...)...)
	if err != nil {
		return nil, err
	}
	if len(l) == 0 {
		return nil, nil
	}
	return l[0], nil
}

func (m *routeros) remover(rota string, filtro ...string) error {
	l, err := m.executar(append([]string{rota + "/print"}, filtro...)...)
	if err != nil {
		return err
	}
	for _, x := range l {
		if x[".id"] != "" {
			if _, err := m.executar(rota+"/remove", "=.id="+x[".id"]); err != nil {
				return err
			}
		}
	}
	return nil
}

func ipPublico(t string) (string, error) {
	a, err := netip.ParseAddr(t)
	if err != nil || !a.Is4() || a.IsPrivate() || a.IsLoopback() || a.IsLinkLocalUnicast() || a.IsMulticast() || a.IsUnspecified() {
		return "", errors.New("no roteador só se bloqueia IP público")
	}
	return a.String(), nil
}

// Fecha portas do próprio roteador para quem vem da internet; a rede interna e a VPN continuam.
func (m *routeros) fecharPortas(marca, prot, portas string) error {
	for _, r := range []string{"10.0.0.0/8", "172.16.0.0/12", "192.168.0.0/16"} {
		x, err := m.um("/ip/firewall/address-list", "?list=SJ-REDES", "?address="+r)
		if err != nil {
			return err
		}
		if x == nil {
			if _, err := m.executar("/ip/firewall/address-list/add", "=list=SJ-REDES", "=address="+r, "=comment="+marcaProt); err != nil {
				return err
			}
		}
	}
	for _, p := range strings.Split(prot, ",") {
		if _, err := m.executar("/ip/firewall/raw/add", "=chain=prerouting", "=action=drop", "=protocol="+p, "=dst-port="+portas, "=dst-address-type=local", "=src-address-list=!SJ-REDES", "=comment="+marca); err != nil {
			return err
		}
	}
	return nil
}

var chavesROS = map[string]string{"bandwidth": "/tool/bandwidth-server", "socks": "/ip/socks", "proxy": "/ip/proxy", "upnp": "/ip/upnp"}

func protegerRouterOS(a Alvo, tipo string, par map[string]string) (string, error) {
	m, _, err := abrirRouterOS(a)
	if err != nil {
		return "", err
	}
	defer m.c.Close()
	switch tipo {
	case "mikrotik_bloquear_ip":
		ip, err := ipPublico(par["ip"])
		if err != nil {
			return "", err
		}
		r, err := m.um("/ip/firewall/raw", "?comment="+listaBloqueio)
		if err != nil {
			return "", err
		}
		if r == nil {
			if _, err := m.executar("/ip/firewall/raw/add", "=chain=prerouting", "=action=drop", "=src-address-list="+listaBloqueio, "=comment="+listaBloqueio); err != nil {
				return "", err
			}
		}
		if x, err := m.um("/ip/firewall/address-list", "?list="+listaBloqueio, "?address="+ip); err != nil || x != nil {
			return "", err
		}
		_, err = m.executar("/ip/firewall/address-list/add", "=list="+listaBloqueio, "=address="+ip, "=comment="+listaBloqueio)
		return "", err
	case "mikrotik_liberar_ip":
		ip, err := ipPublico(par["ip"])
		if err != nil {
			return "", err
		}
		return "", m.remover("/ip/firewall/address-list", "?list="+listaBloqueio, "?address="+ip)
	case "mikrotik_corrigir":
		antes, err := m.corrigir(par["codigo"])
		if err != nil {
			return "", err
		}
		// Confere se ainda consegue entrar; se não, volta na mesma conexão.
		if n, _, e := abrirRouterOS(a); e != nil {
			if v := m.voltar(par["codigo"], antes); v != nil {
				return antes, errors.New("a mudança cortou o acesso e a volta falhou: " + v.Error())
			}
			return "", errors.New("a mudança cortaria o acesso ao roteador; foi desfeita")
		} else {
			n.c.Close()
		}
		return antes, nil
	case "mikrotik_voltar":
		return "", m.voltar(par["codigo"], par["anterior"])
	}
	return "", errors.New("ação não permitida")
}

func (m *routeros) corrigir(c string) (string, error) {
	switch c {
	case "telnet", "ftp":
		x, err := m.um("/ip/service", "?name="+c)
		if err != nil || x == nil {
			return "", errors.Join(err, semServico(x))
		}
		_, err = m.executar("/ip/service/set", "=.id="+x[".id"], "=disabled=yes")
		return x["disabled"], err
	case "bandwidth", "socks", "proxy", "upnp":
		x, err := m.um(chavesROS[c])
		if err != nil || x == nil {
			return "", errors.Join(err, semServico(x))
		}
		_, err = m.executar(chavesROS[c]+"/set", "=enabled=no")
		return x["enabled"], err
	case "dns_aberto":
		if err := m.remover("/ip/firewall/raw", "?comment="+marcaProt+"-dns"); err != nil {
			return "", err
		}
		return "regra", m.fecharPortas(marcaProt+"-dns", "udp,tcp", "53")
	case "gestao_aberta":
		l, err := m.executar("/ip/service/print")
		if err != nil {
			return "", err
		}
		portas := []string{}
		for _, x := range l {
			if x["disabled"] != "true" && num(x["port"]) > 0 && num(x["port"]) < 65536 && len(portas) < 15 {
				portas = append(portas, x["port"])
			}
		}
		if len(portas) == 0 {
			return "", errors.New("nenhum serviço de administração ligado")
		}
		if err := m.remover("/ip/firewall/raw", "?comment="+marcaProt+"-gestao"); err != nil {
			return "", err
		}
		return "regra", m.fecharPortas(marcaProt+"-gestao", "tcp", strings.Join(portas, ","))
	}
	return "", errors.New("correção fora da lista")
}

func semServico(x map[string]string) error {
	if x == nil {
		return errors.New("este roteador não tem o serviço")
	}
	return nil
}

func (m *routeros) voltar(c, antes string) error {
	sim := "no"
	if antes == "true" || antes == "yes" {
		sim = "yes"
	}
	switch c {
	case "telnet", "ftp":
		x, err := m.um("/ip/service", "?name="+c)
		if err != nil || x == nil {
			return errors.Join(err, semServico(x))
		}
		_, err = m.executar("/ip/service/set", "=.id="+x[".id"], "=disabled="+sim)
		return err
	case "bandwidth", "socks", "proxy", "upnp":
		_, err := m.executar(chavesROS[c]+"/set", "=enabled="+sim)
		return err
	case "dns_aberto":
		return m.remover("/ip/firewall/raw", "?comment="+marcaProt+"-dns")
	case "gestao_aberta":
		return m.remover("/ip/firewall/raw", "?comment="+marcaProt+"-gestao")
	}
	return errors.New("correção fora da lista")
}
