package main

import (
	"errors"
	"fmt"
	"net"
	"os/exec"
	"strings"
	"syscall"
	"unsafe"

	"golang.org/x/sys/windows"
	"golang.org/x/sys/windows/registry"
)

// Regras de nome do próprio Windows (NRPT): "estes sites, pergunte a este DNS".
// Não mexe na placa de rede, então VPN, domínio e troca de Wi-Fi continuam iguais.
const (
	chaveNRPT    = `SYSTEM\CurrentControlSet\Services\Dnscache\Parameters\DnsPolicyConfig`
	chaveNRPTGPO = `SOFTWARE\Policies\Microsoft\Windows NT\DNSClient\DnsPolicyConfig`
	prefixoNRPT  = "{534A4359-4245-5201-8000-"
	porRegra     = 50
	maxDesviados = 5000
	chaveNossa   = `SOFTWARE\SJCyberSecurity`
)

func desviarSites(l []string, semDoH bool) error {
	if len(l) > maxDesviados {
		return fmt.Errorf("sites demais para este modo: %d", len(l))
	}
	k, _, err := registry.CreateKey(registry.LOCAL_MACHINE, chaveNRPT, registry.ENUMERATE_SUB_KEYS|registry.CREATE_SUB_KEY|registry.WOW64_64KEY)
	if err != nil {
		return fmt.Errorf("regras de nome do Windows: %w", err)
	}
	defer k.Close()
	velhas := map[string]bool{}
	nomes, _ := k.ReadSubKeyNames(-1)
	for _, n := range nomes {
		if strings.HasPrefix(strings.ToUpper(n), prefixoNRPT) {
			velhas[strings.ToUpper(n)] = true
		}
	}
	if len(l) == 0 && len(velhas) == 0 {
		return politicaDoH(false)
	}
	if len(l) > 0 && temRegraDaEmpresa() {
		return errors.New("este computador já tem regras de DNS definidas pela rede da empresa, e o Windows ignora as nossas")
	}
	for i := 0; i*porRegra < len(l); i++ {
		n := fmt.Sprintf("%s%012X}", prefixoNRPT, i+1)
		delete(velhas, n)
		var sites []string
		for _, s := range l[i*porRegra : min(len(l), (i+1)*porRegra)] {
			// Com o ponto na frente vale para tudo abaixo do site; sem ele, para o próprio site.
			sites = append(sites, "."+s, s)
		}
		r, _, err := registry.CreateKey(k, n, registry.SET_VALUE)
		if err != nil {
			return err
		}
		err = errors.Join(r.SetStringsValue("Name", sites), r.SetStringValue("GenericDNSServers", enderecoPC), r.SetDWordValue("ConfigOptions", 8), r.SetDWordValue("Version", 1))
		r.Close()
		if err != nil {
			return err
		}
	}
	for n := range velhas {
		if err := registry.DeleteKey(k, n); err != nil {
			return err
		}
	}
	avisarDNS()
	return politicaDoH(len(l) > 0 && semDoH)
}

func temRegraDaEmpresa() bool {
	k, err := registry.OpenKey(registry.LOCAL_MACHINE, chaveNRPTGPO, registry.ENUMERATE_SUB_KEYS|registry.WOW64_64KEY)
	if err != nil {
		return false
	}
	defer k.Close()
	n, _ := k.ReadSubKeyNames(1)
	return len(n) > 0
}

// Faz o Windows reler as regras e esquecer as respostas antigas.
func avisarDNS() {
	for _, a := range [][]string{{"sc.exe", "control", "dnscache", "paramchange"}, {"ipconfig.exe", "/flushdns"}} {
		c := exec.Command(sistema32(a[0]), a[1:]...)
		c.SysProcAttr = &syscall.SysProcAttr{HideWindow: true}
		if b, err := c.CombinedOutput(); err != nil {
			registrar("%s: %v %s", a[0], err, cortar(strings.Join(strings.Fields(string(b)), " "), 120))
		}
	}
}

// Política oficial de cada navegador para não usar um DNS próprio, que escaparia do bloqueio.
var politicasDoH = []struct{ chave, nome, texto string }{
	{`SOFTWARE\Policies\Google\Chrome`, "DnsOverHttpsMode", "off"},
	{`SOFTWARE\Policies\Microsoft\Edge`, "DnsOverHttpsMode", "off"},
	{`SOFTWARE\Policies\BraveSoftware\Brave`, "DnsOverHttpsMode", "off"},
	{`SOFTWARE\Policies\Mozilla\Firefox\DNSOverHTTPS`, "Enabled", ""},
}

// Só cria o que não existe e só apaga o que criou: a política da empresa prevalece.
func politicaDoH(ligar bool) error {
	n, _, err := registry.CreateKey(registry.LOCAL_MACHINE, chaveNossa, registry.QUERY_VALUE|registry.SET_VALUE|registry.WOW64_64KEY)
	if err != nil {
		return err
	}
	defer n.Close()
	var erros error
	for _, p := range politicasDoH {
		marca := "DoH " + p.chave
		_, _, err := n.GetIntegerValue(marca)
		nossa := err == nil
		if ligar == nossa {
			continue
		}
		k, _, err := registry.CreateKey(registry.LOCAL_MACHINE, p.chave, registry.QUERY_VALUE|registry.SET_VALUE|registry.WOW64_64KEY)
		if err != nil {
			erros = errors.Join(erros, err)
			continue
		}
		if ligar {
			if _, _, err := k.GetValue(p.nome, nil); errors.Is(err, registry.ErrNotExist) {
				if p.texto != "" {
					err = k.SetStringValue(p.nome, p.texto)
				} else {
					err = k.SetDWordValue(p.nome, 0)
				}
				if err == nil {
					err = n.SetDWordValue(marca, 1)
				}
				erros = errors.Join(erros, err)
			}
		} else {
			if err := k.DeleteValue(p.nome); err != nil && !errors.Is(err, registry.ErrNotExist) {
				erros = errors.Join(erros, err)
			} else {
				_ = n.DeleteValue(marca)
			}
		}
		k.Close()
	}
	return erros
}

// Servidores de DNS das placas ligadas, na ordem do Windows.
func dnsDoSistema() []string {
	tam := uint32(32 << 10)
	for range 3 {
		b := make([]byte, tam)
		p := (*windows.IpAdapterAddresses)(unsafe.Pointer(&b[0]))
		err := windows.GetAdaptersAddresses(windows.AF_INET, windows.GAA_FLAG_INCLUDE_GATEWAYS, 0, p, &tam)
		if errors.Is(err, windows.ERROR_BUFFER_OVERFLOW) {
			continue
		}
		if err != nil {
			return nil
		}
		var com, sem []string
		for ; p != nil; p = p.Next {
			if p.OperStatus != windows.IfOperStatusUp {
				continue
			}
			for d := p.FirstDnsServerAddress; d != nil; d = d.Next {
				ip := d.Address.IP()
				if ip == nil || ip.To4() == nil || ip.IsLoopback() || ip.IsUnspecified() {
					continue
				}
				e := net.JoinHostPort(ip.String(), "53")
				if p.FirstGatewayAddress != nil {
					com = append(com, e)
				} else {
					sem = append(sem, e)
				}
			}
		}
		com = append(com, sem...)
		return com[:min(len(com), 4)]
	}
	return nil
}
