package main

import (
	"net"
	"os"
	"os/exec"
	"strings"
	"testing"
	"time"

	"golang.org/x/sys/windows/registry"
)

// Muda o Windows de verdade: só na máquina descartável do GitHub.
func TestBloqueioNoWindowsReal(t *testing.T) {
	if os.Getenv("SJ_WINDOWS_REAL") != "1" {
		t.Skip("só no CI")
	}
	pastaDNS = func() string { return t.TempDir() }
	resolve := func(n string) string {
		b, _ := exec.Command("powershell", "-NoProfile", "-Command", "(Resolve-DnsName -Name "+n+" -Type A -ErrorAction SilentlyContinue).IPAddress -join ','").CombinedOutput()
		return strings.TrimSpace(string(b))
	}
	if x := resolve("www.instagram.com"); x == "" || strings.Contains(x, "0.0.0.0") {
		t.Fatalf("antes: %q", x)
	}
	if len(dnsDoSistema()) == 0 {
		t.Fatal("não achou o DNS do Windows")
	}
	s := novoDNS("https://painel.exemplo")
	defer s.parar()
	s.aplicar(ConfDNS{Versao: "v1", Modo: "pc", SemDoH: true, Acima: []string{"1.1.1.2"},
		Grupos:     []GrupoDNS{{ID: 1, Categorias: []string{"social"}, Permitidos: []string{"developers.facebook.com"}, Registro: "bloqueios"}},
		Categorias: map[string]CategoriaDNS{"social": {Dominios: []string{"instagram.com", "facebook.com"}}}})
	if e := s.situacao(); !e.OK {
		t.Fatalf("situação: %+v", e)
	}
	time.Sleep(3 * time.Second)
	for _, n := range []string{"instagram.com", "www.instagram.com", "m.facebook.com"} {
		if x := resolve(n); x != "" && x != "0.0.0.0" {
			t.Errorf("%s não bloqueou: %q", n, x)
		}
	}
	for _, n := range []string{"developers.facebook.com", "www.google.com", "github.com"} {
		if x := resolve(n); x == "" || strings.Contains(x, "0.0.0.0") {
			t.Errorf("%s deveria abrir: %q", n, x)
		}
	}
	if _, err := net.LookupHost("github.com"); err != nil {
		t.Error(err)
	}
	k, err := registry.OpenKey(registry.LOCAL_MACHINE, `SOFTWARE\Policies\Google\Chrome`, registry.QUERY_VALUE)
	if err != nil {
		t.Fatal(err)
	}
	v, _, _ := k.GetStringValue("DnsOverHttpsMode")
	k.Close()
	if v != "off" {
		t.Errorf("Chrome: %q", v)
	}
	s.parar()
	time.Sleep(2 * time.Second)
	if x := resolve("www.instagram.com"); x == "" || strings.Contains(x, "0.0.0.0") {
		t.Errorf("depois de desligar: %q", x)
	}
	if k, err := registry.OpenKey(registry.LOCAL_MACHINE, `SOFTWARE\Policies\Google\Chrome`, registry.QUERY_VALUE); err == nil {
		if _, _, err := k.GetStringValue("DnsOverHttpsMode"); err == nil {
			t.Error("política do Chrome ficou para trás")
		}
		k.Close()
	}
}
