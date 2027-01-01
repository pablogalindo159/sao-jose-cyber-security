package main

import (
	"bytes"
	"context"
	"encoding/hex"
	"errors"
	"fmt"
	"io/fs"
	"net/netip"
	"os"
	"os/exec"
	"path/filepath"
	"strings"
	"time"
	"unsafe"

	"golang.org/x/sys/unix"
)

var pastaProtecao = func() string {
	e, err := os.Executable()
	if err != nil {
		return "protecao"
	}
	return filepath.Join(filepath.Dir(e), "protecao")
}

func iscasPadrao() []string    { return []string{"/srv/samba"} }
func vigiadasPadrao() []string { return []string{"/srv/samba", "/home"} }

func esconderArquivo(string) {}
func mostrarArquivo(string)  {}

func nft(regras string) error {
	c := exec.Command("nft", "-f", "-")
	c.Stdin = strings.NewReader(regras)
	b, err := c.CombinedOutput()
	if errors.Is(err, exec.ErrNotFound) {
		return errors.New("instale o nftables nesta máquina")
	}
	if err != nil {
		return errors.New(cortar(string(b), 200))
	}
	return nil
}

func separarIPs(ips []string) (v4, v6 []string) {
	for _, t := range ips {
		if a, err := netip.ParseAddr(t); err == nil && a.Is4() {
			v4 = append(v4, a.String())
		} else if err == nil {
			v6 = append(v6, a.String())
		}
	}
	return
}

// Corta tudo, inclusive conexões abertas, menos o painel, o DNS e o DHCP.
func isolarRede(ips []netip.Addr, porta int) error {
	var t []string
	for _, a := range ips {
		t = append(t, a.String())
	}
	v4, v6 := separarIPs(t)
	var b strings.Builder
	regra := func(sentido, lado string) {
		if len(v4) > 0 {
			fmt.Fprintf(&b, "  ip %saddr { %s } tcp %sport %d accept\n", sentido, strings.Join(v4, ", "), sentido, porta)
		}
		if len(v6) > 0 {
			fmt.Fprintf(&b, "  ip6 %saddr { %s } tcp %sport %d accept\n", sentido, strings.Join(v6, ", "), sentido, porta)
		}
		fmt.Fprintf(&b, "  udp %sport { 53, 67, 547 } accept\n  tcp %sport 53 accept\n  icmpv6 type { nd-router-advert, nd-neighbor-solicit, nd-neighbor-advert } accept\n }\n", sentido, sentido)
		_ = lado
	}
	b.WriteString("table inet sj_isolamento\ndelete table inet sj_isolamento\ntable inet sj_isolamento {\n chain entrada {\n  type filter hook input priority -200; policy drop;\n  iif lo accept\n")
	regra("s", "")
	b.WriteString(" chain saida {\n  type filter hook output priority -200; policy drop;\n  oif lo accept\n")
	regra("d", "")
	b.WriteString(" chain passagem {\n  type filter hook forward priority -200; policy drop;\n }\n}\n")
	return nft(b.String())
}

func desligarMaquina(string) error {
	c, err := exec.LookPath("systemctl")
	if err != nil {
		return err
	}
	// O tempo curto deixa o aviso chegar ao painel.
	time.AfterFunc(10*time.Second, func() {
		if b, err := exec.Command(c, "poweroff").CombinedOutput(); err != nil {
			registrar("Não desligou: %s %s", err, cortar(string(b), 150))
		}
	})
	return nil
}

func liberarRede() error {
	return nft("table inet sj_isolamento\ndelete table inet sj_isolamento\n")
}

func bloquearIPs(l []string) error {
	s := "table inet sj_bloqueio\ndelete table inet sj_bloqueio\n"
	v4, v6 := separarIPs(l)
	if len(l) > 0 {
		s += "table inet sj_bloqueio {\n chain entrada {\n  type filter hook input priority -190; policy accept;\n"
		if len(v4) > 0 {
			s += "  ip saddr { " + strings.Join(v4, ", ") + " } drop\n"
		}
		if len(v6) > 0 {
			s += "  ip6 saddr { " + strings.Join(v6, ", ") + " } drop\n"
		}
		s += " }\n}\n"
	}
	return nft(s)
}

func roteadoresEDNS() []netip.Addr {
	var r []netip.Addr
	for _, l := range strings.Split(ler("/proc/net/route"), "\n") {
		c := strings.Fields(l)
		if len(c) > 2 && c[1] == "00000000" {
			if b, err := hex.DecodeString(c[2]); err == nil && len(b) == 4 {
				r = append(r, netip.AddrFrom4([4]byte{b[3], b[2], b[1], b[0]}))
			}
		}
	}
	for _, l := range strings.Split(ler("/etc/resolv.conf"), "\n") {
		if c := strings.Fields(l); len(c) > 1 && c[0] == "nameserver" {
			if a, err := netip.ParseAddr(c[1]); err == nil {
				r = append(r, a)
			}
		}
	}
	return r
}

const maxPastas = 8000

func observarPasta(ctx context.Context, raiz string, f func(string, bool)) {
	fd, err := unix.InotifyInit1(unix.IN_CLOEXEC | unix.IN_NONBLOCK)
	if err != nil {
		registrar("Proteção: não foi possível vigiar %s: %v", raiz, err)
		return
	}
	defer unix.Close(fd)
	nomes := map[int32]string{}
	var somar func(string)
	somar = func(p string) {
		_ = filepath.WalkDir(p, func(c string, d fs.DirEntry, err error) error {
			if err != nil || !d.IsDir() {
				return nil
			}
			if len(nomes) >= maxPastas {
				return fs.SkipAll
			}
			if w, err := unix.InotifyAddWatch(fd, c, unix.IN_CLOSE_WRITE|unix.IN_MOVED_TO|unix.IN_CREATE|unix.IN_ONLYDIR); err == nil {
				nomes[int32(w)] = c
			}
			return nil
		})
	}
	somar(raiz)
	b := make([]byte, 64<<10)
	for ctx.Err() == nil {
		if n, _ := unix.Poll([]unix.PollFd{{Fd: int32(fd), Events: unix.POLLIN}}, 1000); n <= 0 {
			continue
		}
		n, err := unix.Read(fd, b)
		if err != nil {
			continue
		}
		for i := 0; i+unix.SizeofInotifyEvent <= n; {
			e := (*unix.InotifyEvent)(unsafe.Pointer(&b[i]))
			fim := i + unix.SizeofInotifyEvent + int(e.Len)
			nome := string(bytes.TrimRight(b[i+unix.SizeofInotifyEvent:fim], "\x00"))
			i = fim
			p := filepath.Join(nomes[e.Wd], nome)
			if e.Mask&unix.IN_ISDIR != 0 {
				if e.Mask&(unix.IN_CREATE|unix.IN_MOVED_TO) != 0 {
					somar(p)
				}
				continue
			}
			f(p, e.Mask&(unix.IN_CREATE|unix.IN_MOVED_TO) != 0)
		}
	}
}

func lerFraquezas() []Fraqueza {
	s := strings.ToLower(comando("sshd", "-T"))
	if s == "" {
		return nil
	}
	return []Fraqueza{{"ssh_root", strings.Contains(s, "permitrootlogin yes")}, {"ssh_senha", strings.Contains(s, "passwordauthentication yes")}}
}

func corrigirFraqueza(string) (string, error) {
	return "", errors.New("no Linux esta correção é manual")
}
func voltarFraqueza(string, string) error { return errors.New("no Linux esta correção é manual") }
