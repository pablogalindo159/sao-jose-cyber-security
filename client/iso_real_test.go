//go:build linux

package main

import (
	"net"
	"net/netip"
	"os"
	"os/exec"
	"testing"
	"time"
)

// Só roda dentro de uma rede separada (unshare -n), para não cortar a máquina de quem testa.
func TestIsolamentoReal(t *testing.T) {
	if os.Getenv("SJ_REDE_SEPARADA") == "" {
		t.Skip("precisa de rede separada")
	}
	sh := func(s string) {
		if b, err := exec.Command("sh", "-c", s).CombinedOutput(); err != nil {
			t.Fatalf("%s: %s", s, b)
		}
	}
	sh("ip link set lo up; ip netns add fora; ip link add v0 type veth peer name v1 netns fora; ip addr add 10.77.0.2/24 dev v0; ip link set v0 up; ip netns exec fora sh -c 'ip addr add 10.77.0.1/24 dev v1; ip addr add 10.77.0.9/24 dev v1; ip link set v1 up; ip link set lo up'")
	defer exec.Command("ip", "netns", "del", "fora").Run()
	for _, x := range []string{"10.77.0.1 443", "10.77.0.1 445", "10.77.0.9 445"} {
		var h, p string
		h, p = x[:9], x[10:]
		c := exec.Command("ip", "netns", "exec", "fora", "python3", "-c", "import socket,sys\ns=socket.socket();s.setsockopt(1,2,1);s.bind((sys.argv[1],int(sys.argv[2])));s.listen()\nl=[]\nwhile 1:\n c,_=s.accept();l.append(c);c.send(b'oi')", h, p)
		if err := c.Start(); err != nil {
			t.Fatal(err)
		}
		defer c.Process.Kill()
	}
	time.Sleep(time.Second)
	abre := func(e string) bool {
		c, err := net.DialTimeout("tcp", e, 700*time.Millisecond)
		if err == nil {
			c.Close()
		}
		return err == nil
	}
	l, err := net.Listen("tcp", "10.77.0.2:3389")
	if err != nil {
		t.Fatal(err)
	}
	defer l.Close()
	deFora := func(origem string) bool {
		return exec.Command("ip", "netns", "exec", "fora", "python3", "-c", "import socket,sys\nsocket.create_connection(('10.77.0.2',3389),1,(sys.argv[1],0))", origem).Run() == nil
	}
	aberta, err := net.Dial("tcp", "10.77.0.1:445")
	if err != nil {
		t.Fatal(err)
	}
	confere := func(fase string, painel, arquivos, entra1, entra9 bool) {
		t.Helper()
		if a, b, c, d := abre("10.77.0.1:443"), abre("10.77.0.1:445"), deFora("10.77.0.1"), deFora("10.77.0.9"); a != painel || b != arquivos || c != entra1 || d != entra9 {
			t.Errorf("%s: painel=%v arquivos=%v entra1=%v entra9=%v", fase, a, b, c, d)
		}
	}
	confere("antes", true, true, true, true)
	if err := bloquearIPs([]string{"10.77.0.9"}); err != nil {
		t.Fatal(err)
	}
	confere("IP bloqueado", true, true, true, false)
	for range 2 { // repetir não pode dar erro
		if err := isolarRede([]netip.Addr{netip.MustParseAddr("10.77.0.1")}, 443); err != nil {
			t.Fatal(err)
		}
	}
	confere("isolada", true, false, false, false)
	_ = aberta.SetReadDeadline(time.Now().Add(200 * time.Millisecond))
	_, _ = aberta.Read(make([]byte, 2))
	sh("ss -tn 2>/dev/null | true")
	if err := liberarRede(); err != nil {
		t.Fatal(err)
	}
	confere("liberada, IP ainda bloqueado", true, true, true, false)
	if err := bloquearIPs(nil); err != nil {
		t.Fatal(err)
	}
	confere("tudo normal", true, true, true, true)
}
