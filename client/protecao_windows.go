package main

import (
	"context"
	"errors"
	"fmt"
	"net/netip"
	"os"
	"os/exec"
	"path/filepath"
	"strconv"
	"strings"
	"syscall"
	"unsafe"

	"golang.org/x/sys/windows"
	"golang.org/x/sys/windows/registry"
)

var pastaProtecao = func() string { return filepath.Join(pastaDados(), "protecao") }

func publicos() string {
	d := os.Getenv("SystemDrive")
	if d == "" {
		d = "C:"
	}
	return filepath.Join(d+`\`, "Users")
}

func iscasPadrao() []string    { return []string{filepath.Join(publicos(), "Public", "Documents")} }
func vigiadasPadrao() []string { return []string{publicos()} }

func esconderArquivo(p string) {
	if n, err := windows.UTF16PtrFromString(p); err == nil {
		_ = windows.SetFileAttributes(n, windows.FILE_ATTRIBUTE_HIDDEN)
	}
}

func mostrarArquivo(p string) {
	if n, err := windows.UTF16PtrFromString(p); err == nil {
		_ = windows.SetFileAttributes(n, windows.FILE_ATTRIBUTE_NORMAL)
	}
}

func fw(a ...string) error {
	c := exec.Command(sistema32("netsh.exe"), append([]string{"advfirewall"}, a...)...)
	c.SysProcAttr = &syscall.SysProcAttr{HideWindow: true}
	if b, err := c.CombinedOutput(); err != nil {
		return errors.New(cortar(strings.Join(strings.Fields(string(b)), " "), 180))
	}
	return nil
}

func copiaFirewall() string { return filepath.Join(pastaProtecao(), "firewall-antes.wfw") }

// Guarda o firewall como está e fecha tudo, menos o app, o acesso remoto, o DNS e o DHCP.
func isolarRede([]netip.Addr, int) error {
	if err := prepararPasta(pastaProtecao()); err != nil {
		return err
	}
	// Já existe cópia: a máquina estava isolada. Salvar de novo perderia o estado original.
	if _, err := os.Stat(copiaFirewall()); err != nil {
		if err := fw("export", copiaFirewall()); err != nil {
			_ = os.Remove(copiaFirewall())
			return fmt.Errorf("cópia do firewall: %w", err)
		}
	}
	exe, err := os.Executable()
	if err != nil {
		return err
	}
	passos := [][]string{
		{"firewall", "set", "rule", "name=all", "dir=out", "new", "enable=no"},
		{"firewall", "add", "rule", "name=SJ Isolamento", "dir=out", "action=allow", "program=" + exe},
		{"firewall", "add", "rule", "name=SJ Isolamento", "dir=out", "action=allow", "protocol=UDP", "remoteport=53"},
		{"firewall", "add", "rule", "name=SJ Isolamento", "dir=out", "action=allow", "protocol=TCP", "remoteport=53"},
		{"firewall", "add", "rule", "name=SJ Isolamento", "dir=out", "action=allow", "protocol=UDP", "remoteport=67"},
	}
	if r := caminhoRustDesk(); r != "" {
		if _, err := os.Stat(r); err == nil {
			passos = append(passos, []string{"firewall", "add", "rule", "name=SJ Isolamento", "dir=out", "action=allow", "program=" + r})
		}
	}
	passos = append(passos, []string{"set", "allprofiles", "firewallpolicy", "blockinboundalways,blockoutbound"}, []string{"set", "allprofiles", "state", "on"})
	for i, p := range passos {
		// O primeiro falha se não houver regra de saída nenhuma: não é problema.
		if err := fw(p...); err != nil && i > 0 {
			_ = liberarRede()
			return err
		}
	}
	return nil
}

var segundosDesligar = 10

// O tempo curto deixa o aviso chegar ao painel e aparecer na tela.
func desligarMaquina(string) error {
	c := exec.Command(sistema32("shutdown.exe"), "/s", "/f", "/t", strconv.Itoa(segundosDesligar), "/c", "Proteção da Informática São José: este computador vai desligar para parar um vírus que está alterando arquivos. Não ligue de novo. Chame: (41) 3283-0558.")
	c.SysProcAttr = &syscall.SysProcAttr{HideWindow: true}
	if b, err := c.CombinedOutput(); err != nil {
		return errors.New(cortar(strings.Join(strings.Fields(string(b)), " ")+" "+err.Error(), 180))
	}
	return nil
}

func liberarRede() error {
	if _, err := os.Stat(copiaFirewall()); err != nil {
		return nil
	}
	if err := fw("import", copiaFirewall()); err != nil {
		return err
	}
	return os.Remove(copiaFirewall())
}

func bloquearIPs(l []string) error {
	_ = fw("firewall", "delete", "rule", "name=SJ Bloqueio")
	if len(l) == 0 {
		return nil
	}
	return fw("firewall", "add", "rule", "name=SJ Bloqueio", "dir=in", "action=block", "remoteip="+strings.Join(l, ","))
}

func roteadoresEDNS() []netip.Addr {
	tam := uint32(32 << 10)
	var r []netip.Addr
	for range 3 {
		b := make([]byte, tam)
		p := (*windows.IpAdapterAddresses)(unsafe.Pointer(&b[0]))
		err := windows.GetAdaptersAddresses(windows.AF_UNSPEC, windows.GAA_FLAG_INCLUDE_GATEWAYS, 0, p, &tam)
		if errors.Is(err, windows.ERROR_BUFFER_OVERFLOW) {
			continue
		}
		if err != nil {
			return nil
		}
		soma := func(s windows.SocketAddress) {
			if a, ok := netip.AddrFromSlice(s.IP()); ok {
				r = append(r, a.Unmap())
			}
		}
		for ; p != nil; p = p.Next {
			for g := p.FirstGatewayAddress; g != nil; g = g.Next {
				soma(g.Address)
			}
			for d := p.FirstDnsServerAddress; d != nil; d = d.Next {
				soma(d.Address)
			}
		}
		return r
	}
	return r
}

func observarPasta(ctx context.Context, raiz string, f func(string, bool)) {
	n, err := windows.UTF16PtrFromString(raiz)
	if err != nil {
		return
	}
	h, err := windows.CreateFile(n, windows.FILE_LIST_DIRECTORY, windows.FILE_SHARE_READ|windows.FILE_SHARE_WRITE|windows.FILE_SHARE_DELETE, nil, windows.OPEN_EXISTING, windows.FILE_FLAG_BACKUP_SEMANTICS, 0)
	if err != nil {
		registrar("Proteção: não foi possível vigiar %s: %v", raiz, err)
		return
	}
	// Cancelar a leitura pendente é o que solta a rotina quando a proteção é desligada.
	fim := make(chan struct{})
	go func() {
		select {
		case <-ctx.Done():
			_ = windows.CancelIoEx(h, nil)
		case <-fim:
		}
	}()
	defer func() { close(fim); windows.CloseHandle(h) }()
	b := make([]byte, 64<<10)
	for ctx.Err() == nil {
		var lidos uint32
		err := windows.ReadDirectoryChanges(h, &b[0], uint32(len(b)), true, windows.FILE_NOTIFY_CHANGE_FILE_NAME|windows.FILE_NOTIFY_CHANGE_LAST_WRITE, &lidos, nil, 0)
		if err != nil {
			return
		}
		for i := uint32(0); lidos > 0 && i < lidos; {
			e := (*windows.FileNotifyInformation)(unsafe.Pointer(&b[i]))
			nome := windows.UTF16ToString(unsafe.Slice(&e.FileName, e.FileNameLength/2))
			if e.Action != windows.FILE_ACTION_REMOVED && e.Action != windows.FILE_ACTION_RENAMED_OLD_NAME {
				f(filepath.Join(raiz, nome), e.Action != windows.FILE_ACTION_MODIFIED)
			}
			if e.NextEntryOffset == 0 {
				break
			}
			i += e.NextEntryOffset
		}
	}
}

// ---- configuração fraca: valor no registro, seguro e fácil de desfazer

type ajusteReg struct {
	chave, nome string
	bom         uint64
	padrao      uint64 // o que vale quando o valor não existe
	fraco       func(uint64) bool
}

var ajustesReg = map[string]ajusteReg{
	"smb1":    {`SYSTEM\CurrentControlSet\Services\LanmanServer\Parameters`, "SMB1", 0, 0, func(v uint64) bool { return v == 1 }},
	"rdp_nla": {`SYSTEM\CurrentControlSet\Control\Terminal Server\WinStations\RDP-Tcp`, "UserAuthentication", 1, 1, func(v uint64) bool { return v == 0 }},
	"llmnr":   {`SOFTWARE\Policies\Microsoft\Windows NT\DNSClient`, "EnableMulticast", 0, 1, func(v uint64) bool { return v != 0 }},
	"autorun": {`SOFTWARE\Microsoft\Windows\CurrentVersion\Policies\Explorer`, "NoDriveTypeAutoRun", 255, 145, func(v uint64) bool { return v != 255 }},
	"uac":     {`SOFTWARE\Microsoft\Windows\CurrentVersion\Policies\System`, "EnableLUA", 1, 1, func(v uint64) bool { return v == 0 }},
}

func lerReg(a ajusteReg) (uint64, bool) {
	k, err := registry.OpenKey(registry.LOCAL_MACHINE, a.chave, registry.QUERY_VALUE|registry.WOW64_64KEY)
	if err != nil {
		return a.padrao, false
	}
	defer k.Close()
	v, _, err := k.GetIntegerValue(a.nome)
	if err != nil {
		return a.padrao, false
	}
	return v, true
}

func lerFraquezas() []Fraqueza {
	r := []Fraqueza{}
	for _, c := range []string{"smb1", "rdp_nla", "llmnr", "autorun", "uac"} {
		v, _ := lerReg(ajustesReg[c])
		r = append(r, Fraqueza{c, ajustesReg[c].fraco(v)})
	}
	return r
}

func corrigirFraqueza(c string) (string, error) {
	a, ok := ajustesReg[c]
	if !ok || c == "uac" {
		return "", errors.New("correção fora da lista")
	}
	antes := "ausente"
	if v, tem := lerReg(a); tem {
		antes = strconv.FormatUint(v, 10)
	}
	k, _, err := registry.CreateKey(registry.LOCAL_MACHINE, a.chave, registry.SET_VALUE|registry.WOW64_64KEY)
	if err != nil {
		return "", err
	}
	defer k.Close()
	return antes, k.SetDWordValue(a.nome, uint32(a.bom))
}

func voltarFraqueza(c, antes string) error {
	a, ok := ajustesReg[c]
	if !ok {
		return errors.New("correção fora da lista")
	}
	k, err := registry.OpenKey(registry.LOCAL_MACHINE, a.chave, registry.SET_VALUE|registry.WOW64_64KEY)
	if err != nil {
		return err
	}
	defer k.Close()
	if antes == "ausente" {
		return k.DeleteValue(a.nome)
	}
	v, err := strconv.ParseUint(antes, 10, 32)
	if err != nil {
		return errors.New("valor anterior inválido")
	}
	return k.SetDWordValue(a.nome, uint32(v))
}
