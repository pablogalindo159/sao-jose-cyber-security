package main

import (
	"bufio"
	"context"
	"errors"
	"io"
	"os"
	"os/exec"
	"path/filepath"
	"regexp"
	"runtime"
	"sort"
	"strconv"
	"strings"
	"syscall"
	"time"
)

const plataforma = "linux"

var programaPing, argumentosPing = "ping", []string{"-n", "-c", "4", "-i", "0.3", "-W", "2"}

var saidaLog io.Writer = os.Stderr

func pastaDados() string { return "/etc/sj-cyber" }

func prepararPasta(p string) error {
	if err := os.MkdirAll(p, 0o700); err != nil {
		return err
	}
	return os.Chmod(p, 0o700)
}

func ler(p string) string {
	b, _ := os.ReadFile(p)
	return strings.TrimSpace(string(b))
}

func identificador() string {
	if id := ler("/etc/machine-id"); id != "" {
		return id + ":" + ler("/sys/class/dmi/id/product_uuid")
	}
	return ""
}

func versaoSO() string {
	for _, l := range strings.Split(ler("/etc/os-release"), "\n") {
		if v, ok := strings.CutPrefix(l, "PRETTY_NAME="); ok {
			return strings.Trim(v, `"`)
		}
	}
	return "Linux"
}

func sistema() (string, string) {
	if t, _ := os.Readlink("/etc/systemd/system/default.target"); strings.Contains(t, "graphical") {
		return "estacao", versaoSO()
	}
	return "servidor", versaoSO()
}

func temposCPU() cpuTempos {
	var t cpuTempos
	c := strings.Fields(strings.SplitN(ler("/proc/stat"), "\n", 2)[0])
	for i, s := range c {
		// 1..8: guest (9 e 10) já está incluído em user.
		if i == 0 || i > 8 {
			continue
		}
		v, _ := strconv.ParseUint(s, 10, 64)
		t.total += v
		if i == 4 || i == 5 {
			t.ocioso += v
		}
	}
	return t
}

func memoria() (total, livre uint64) {
	for _, l := range strings.Split(ler("/proc/meminfo"), "\n") {
		c := strings.Fields(l)
		if len(c) < 2 {
			continue
		}
		v, _ := strconv.ParseUint(c[1], 10, 64)
		switch c[0] {
		case "MemTotal:":
			total = v * 1024
		case "MemAvailable:":
			livre = v * 1024
		}
	}
	return
}

func usoMemoria() float64 {
	t, l := memoria()
	return pct(float64(t)-float64(l), float64(t))
}

func ligadaHa() uint64 {
	c := strings.Fields(ler("/proc/uptime"))
	if len(c) == 0 {
		return 0
	}
	v, _ := strconv.ParseFloat(c[0], 64)
	return uint64(v)
}

func discos() []Disco {
	tipos := map[string]bool{"ext2": true, "ext3": true, "ext4": true, "xfs": true, "btrfs": true, "zfs": true, "f2fs": true, "jfs": true, "vfat": true, "ntfs3": true, "fuseblk": true}
	vistos := map[string]bool{}
	r := []Disco{}
	// A lista do processo 1 mostra os discos como o sistema os vê, fora do isolamento do serviço.
	f, err := os.Open("/proc/1/mounts")
	if err != nil {
		f, err = os.Open("/proc/mounts")
	}
	if err != nil {
		return r
	}
	defer f.Close()
	for s := bufio.NewScanner(f); s.Scan(); {
		c := strings.Fields(s.Text())
		if len(c) < 4 || c[3] == "ro" || strings.HasPrefix(c[3], "ro,") || !tipos[c[2]] || vistos[c[0]] || strings.HasPrefix(c[0], "/dev/loop") {
			continue
		}
		var st syscall.Statfs_t
		if syscall.Statfs(strings.ReplaceAll(c[1], `\040`, " "), &st) != nil || st.Blocks == 0 {
			continue
		}
		vistos[c[0]] = true
		usado := st.Blocks - st.Bfree
		r = append(r, Disco{cortar(c[1], 100), st.Blocks * uint64(st.Bsize), pct(float64(usado), float64(usado+st.Bavail))})
	}
	return r
}

func comando(nome string, a ...string) string {
	ctx, f := context.WithTimeout(context.Background(), 30*time.Second)
	defer f()
	c := exec.CommandContext(ctx, nome, a...)
	c.Env = append(os.Environ(), "LC_ALL=C")
	b, _ := c.Output()
	return strings.TrimSpace(string(b))
}

func lerSeguranca() *Seguranca {
	s := &Seguranca{}
	sim := true
	if strings.Contains(comando("ufw", "status"), "Status: active") || comando("firewall-cmd", "--state") == "running" {
		s.Firewall = &sim
	}
	// Sem ufw/firewalld ativo pode haver regras próprias: fica "não informado".
	return s
}

var reSSHFalha = regexp.MustCompile(`Failed \S+ for (?:invalid user )?(.*) from ([0-9a-fA-F.:]+) port`)
var reSSHOK = regexp.MustCompile(`Accepted (\S+) for (.*) from ([0-9a-fA-F.:]+) port`)
var reUsuario = regexp.MustCompile(`new user: name=([^,]+)`)

func lerJournal(s string) []Evento {
	r := []Evento{}
	for _, l := range strings.Split(s, "\n") {
		if m := reSSHFalha.FindStringSubmatch(l); m != nil {
			r = append(r, Evento{Tipo: "login_falha", Usuario: cortar(m[1], 100), IP: cortar(m[2], 45), Detalhe: "SSH"})
		} else if m := reSSHOK.FindStringSubmatch(l); m != nil {
			r = append(r, Evento{Tipo: "login_ok", Usuario: cortar(m[2], 100), IP: cortar(m[3], 45), Detalhe: "SSH"})
		} else if m := reUsuario.FindStringSubmatch(l); m != nil {
			r = append(r, Evento{Tipo: "usuario_criado", Usuario: cortar(m[1], 100)})
		}
	}
	return juntarEventos(r)
}

func coletaLenta(desde time.Time) Lenta {
	l := Lenta{Seguranca: lerSeguranca()}
	l.Eventos = lerJournal(comando("journalctl", "-q", "--no-pager", "-o", "cat", "-t", "sshd", "-t", "sshd-session", "-t", "useradd", "--since", "@"+strconv.FormatInt(desde.Unix(), 10)))
	zs, _ := filepath.Glob("/sys/class/thermal/thermal_zone*/temp")
	for _, z := range zs {
		if v, err := strconv.ParseFloat(ler(z), 64); err == nil && v > 0 && v < 150000 && (l.Temperatura == nil || v/1000 > *l.Temperatura) {
			t := v / 1000
			l.Temperatura = &t
		}
	}
	return l
}

func tabelaARP() string { return ler("/proc/net/arp") }

func reiniciarServico(n string) error {
	b, err := exec.Command("systemctl", "restart", "--", n).CombinedOutput()
	if err != nil {
		return errors.New(strings.TrimSpace(string(b)))
	}
	return nil
}

func atualizacoesPendentes() *Atualizacoes {
	a := &Atualizacoes{}
	if s := comando("apt-get", "-s", "-o", "Debug::NoLocking=1", "upgrade"); s != "" {
		for _, l := range strings.Split(s, "\n") {
			if strings.HasPrefix(l, "Inst ") {
				a.Pendentes++
				if strings.Contains(strings.ToLower(l), "security") {
					a.Seguranca++
				}
			}
		}
	} else if s := comando("dnf", "-q", "-C", "updateinfo", "list", "--security"); s != "" {
		a.Seguranca = len(strings.Split(s, "\n"))
		a.Pendentes = a.Seguranca
	} else {
		return nil
	}
	_, err := os.Stat("/run/reboot-required")
	a.Reiniciar = err == nil
	return a
}

func servicoAtivo(n string) bool { return comando("systemctl", "is-active", "--", n) == "active" }

func caminhoRustDesk() string { return "/usr/bin/rustdesk" }

func inventario() Inventario {
	t, _ := memoria()
	i := Inventario{Nucleos: runtime.NumCPU(), MemoriaTotal: t, Arquitetura: runtime.GOARCH, SistemaVersao: versaoSO()}
	for k, d := range map[string]*string{"sys_vendor": &i.Fabricante, "product_name": &i.Modelo, "product_serial": &i.Serie} {
		*d = ler(filepath.Join("/sys/class/dmi/id", k))
	}
	for _, l := range strings.Split(ler("/proc/cpuinfo"), "\n") {
		if k, v, ok := strings.Cut(l, ":"); ok && strings.TrimSpace(k) == "model name" {
			i.Processador = v
			break
		}
	}
	saida := comando("dpkg-query", "-W", "-f", "${db:Status-Abbrev}\t${Package}\t${Version}\n")
	if saida == "" {
		saida = comando("rpm", "-qa", "--qf", "ii\t%{NAME}\t%{VERSION}-%{RELEASE}\n")
	}
	i.Programas = []Programa{}
	for _, l := range strings.Split(saida, "\n") {
		if c := strings.Split(l, "\t"); len(c) == 3 && strings.HasPrefix(c[0], "ii") {
			i.Programas = append(i.Programas, Programa{c[1], c[2]})
		}
	}
	sort.Slice(i.Programas, func(a, b int) bool { return i.Programas[a].Nome < i.Programas[b].Nome })
	return i
}

// Fica junto do programa: o serviço só pode gravar ali.
var pastaDNS = func() string {
	e, err := os.Executable()
	if err != nil {
		return "dns"
	}
	return filepath.Join(filepath.Dir(e), "dns")
}

// No Linux, a regra de firewall é de quem administra o servidor.
func liberarDNS(bool) {}

func portaOcupada(err error) bool { return errors.Is(err, syscall.EADDRINUSE) }
