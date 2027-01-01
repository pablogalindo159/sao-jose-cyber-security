package main

import (
	"fmt"
	"io"
	"net/http"
	"os"
	"strings"
	"testing"
	"time"
)

// Roda contra um RouterOS de verdade (CHR) no CI: ether1 e ether2 são dois links, ether3 é a rede interna.
func TestLinksNoRouterOSReal(t *testing.T) {
	if os.Getenv("SJ_ROUTEROS") == "" {
		t.Skip("só no CI")
	}
	a := Alvo{ID: 1, IP: os.Getenv("SJ_ROUTEROS"), IntPorta: 8728, Usuario: "admin"}
	abre := func() *routeros {
		m, _, err := abrirRouterOS(a)
		if err != nil {
			t.Fatal(err)
		}
		return m
	}
	cicloLinks, tempoGuarda = 5, 90*time.Second
	testarSaida = func() error { return testarURL("https://github.com/robots.txt") }
	m := abre()
	defer m.c.Close()
	ver := func(titulo string) *Dados {
		t.Helper()
		d := &Dados{}
		lerLinksROS(m, d)
		t.Logf("%s: links=%+v desvio=%+v", titulo, d.Links, d.Desvio)
		return d
	}
	logs := func() {
		l, _ := m.executar("/log/print")
		for _, x := range l[max(0, len(l)-45):] {
			if !strings.Contains(x["message"], "api:admin") {
				t.Log(x["time"], x["topics"], x["message"])
			}
		}
	}
	defer func() {
		if t.Failed() {
			e, _ := m.executar("/system/script/environment/print")
			t.Log("AMBIENTE", e)
			sc, _ := m.um("/system/script", "?name="+marcaLink)
			ag, _ := m.executar("/system/scheduler/print")
			t.Log("AGENDA", ag)
			l, err := m.executar("/system/script/run", "=.id="+sc[".id"])
			t.Log("RODAR", sc["run-count"], sc["invalid"], sc["last-started"], l, err)
			// Acha a linha que o roteador não aceita.
			linhas := strings.Split(sc["source"], "\r\n")
			for i := range linhas {
				l, err := m.executar("/execute", "=script="+strings.Join(linhas[:i+1], "\r\n")+"\r\n:log info \"LINHA "+fmt.Sprint(i)+" ok\"")
				if err != nil {
					t.Log("LINHA", i, err, l)
				}
				time.Sleep(4 * time.Second)
			}
			logs()
		}
	}()
	bytes := func(i string) uint64 { x, _ := m.um("/interface", "?name="+i); return num(x["rx-byte"]) }
	baixar := func(n int64) error {
		h := &http.Client{Timeout: 60 * time.Second, Transport: &http.Transport{DisableKeepAlives: true, DisableCompression: true}}
		r, err := h.Get("https://raw.githubusercontent.com/StevenBlack/hosts/master/hosts")
		if err != nil {
			return err
		}
		defer r.Body.Close()
		_, err = io.CopyN(io.Discard, r.Body, n)
		return err
	}
	por := func() string {
		time.Sleep(3 * time.Second)
		x, y := bytes("ether1"), bytes("ether2")
		if err := baixar(150000); err != nil {
			t.Fatalf("sem internet: %v", err)
		}
		time.Sleep(1500 * time.Millisecond)
		x, y = bytes("ether1")-x, bytes("ether2")-y
		if x+y < 30000 {
			t.Fatalf("contadores: %d %d", x, y)
		}
		if y > x {
			return "ether2"
		}
		return "ether1"
	}
	contar := func(rota string) int { l, _ := m.executar(rota + "/print"); return len(l) }
	rotas := []string{"/ip/firewall/mangle", "/ip/firewall/nat", "/ip/firewall/filter", "/ip/route", "/routing/table", "/ip/dns/static", "/ip/firewall/address-list", "/interface/list", "/interface/list/member", "/system/script", "/system/scheduler"}
	antes := map[string]int{}
	for _, r := range rotas {
		antes[r] = contar(r)
	}

	d := ver("começo")
	if len(d.Links) != 2 || !d.Links[0].Uso || d.Links[0].ID != "ether1" || !d.Links[0].Principal || !d.Links[1].OK || d.Links[1].Uso || d.Desvio != nil {
		t.Fatal("leitura dos links")
	}
	if x := por(); x != "ether1" {
		t.Fatal("deveria sair pelo principal, saiu por", x)
	}

	// Botão de trocar o link.
	if err := linksRouterOS(a, "mikrotik_usar_link", map[string]string{"interface": "ether2"}); err != nil {
		t.Fatal(err)
	}
	if d = ver("no reserva"); !d.Desvio.Tudo || !d.Links[1].Uso || d.Links[0].Uso {
		t.Fatal("leitura depois da troca")
	}
	if x := por(); x != "ether2" {
		t.Fatal("não trocou de link")
	}
	if l, _ := m.executar("/system/scheduler/print", "?name="+guardaLink); len(l) != 0 {
		t.Fatal("a guarda ficou armada")
	}
	// Reserva cai: o próprio roteador volta ao principal.
	id, _ := m.um("/interface", "?name=ether2")
	_, _ = m.executar("/interface/disable", "=.id="+id[".id"])
	time.Sleep(25 * time.Second)
	if d = ver("reserva caiu"); !d.Desvio.Parado || d.Links[1].OK || !d.Links[0].Uso || por() != "ether1" {
		t.Fatal("não voltou ao principal")
	}
	_, _ = m.executar("/interface/enable", "=.id="+id[".id"])
	time.Sleep(35 * time.Second)
	if d = ver("reserva voltou"); d.Desvio.Parado || por() != "ether2" {
		t.Fatal("não voltou ao reserva")
	}
	if err := linksRouterOS(a, "mikrotik_usar_link", map[string]string{"principal": "1"}); err != nil {
		t.Fatal(err)
	}
	if por() != "ether1" {
		t.Fatal("não voltou pelo botão")
	}

	// Balanceamento: só o site pesado sai pelo outro link, e só com o principal cheio.
	par := map[string]string{"interface": "ether2", "down": "1", "up": "1", "liga": "30", "volta": "10", "pesados": "raw.githubusercontent.com", "fixos": "example.com,github.com"}
	if err := linksRouterOS(a, "mikrotik_balancear", par); err != nil {
		t.Fatal(err)
	}
	if d = ver("balanceando"); !d.Desvio.Excesso || d.Desvio.Agora || d.Desvio.Tudo {
		t.Fatal("leitura do balanceamento")
	}
	if por() != "ether1" {
		t.Fatal("desviou com o link vazio")
	}
	fim := time.Now().Add(2 * time.Minute)
	for time.Now().Before(fim) {
		if err := baixar(1500000); err != nil {
			t.Log("download:", err)
		}
		if d = ver("enchendo"); d.Desvio.Agora {
			break
		}
	}
	if !d.Desvio.Agora {
		e, _ := m.executar("/system/script/environment/print")
		t.Log(e)
		sc, _ := m.um("/system/script", "?name="+marcaLink)
		_, err := m.executar("/system/script/run", "=.id="+sc[".id"])
		t.Log("script:", sc["run-count"], err)
		t.Log(sc["source"])
		t.Fatal("encheu e não desviou")
	}
	if d.Desvio.Sites == 0 {
		t.Fatal("não reconheceu o site pesado")
	}
	if x := por(); x != "ether2" {
		t.Fatal("o site pesado não foi para o reserva")
	}
	// O site fixo continua no principal mesmo com o desvio ligado.
	x, y := bytes("ether1"), bytes("ether2")
	for range 3 {
		if err := testarURL("https://github.com/"); err != nil {
			t.Fatal(err)
		}
	}
	time.Sleep(1500 * time.Millisecond)
	if x, y = bytes("ether1")-x, bytes("ether2")-y; y > x/3 {
		t.Fatalf("o site fixo saiu pelo reserva: %d %d", x, y)
	}
	time.Sleep(150 * time.Second)
	if d = ver("calmo"); d.Desvio.Agora {
		t.Fatal("não encerrou o desvio com o link calmo")
	}
	if por() != "ether1" {
		t.Fatal("não voltou ao principal")
	}

	// Falha na prova: desfaz tudo.
	testarSaida = func() error { return fmt.Errorf("de mentira") }
	if err := linksRouterOS(a, "mikrotik_balancear", par); err == nil || !strings.Contains(err.Error(), "Desfiz tudo") {
		t.Fatal("deveria desfazer:", err)
	}
	for _, r := range rotas {
		if n := contar(r); n != antes[r] {
			t.Errorf("sobrou algo em %s: %d, antes %d", r, n, antes[r])
		}
	}
	// App some no meio: a guarda do roteador desliga o desvio.
	testarSaida = func() error { return testarURL("https://github.com/robots.txt") }
	if err := m.instalarLinks(pedidoLinks{reserva: "ether2"}); err != nil {
		t.Fatal(err)
	}
	tu, _ := m.um("/ip/firewall/mangle", "?comment="+marcaLink+" tudo")
	_, _ = m.executar("/ip/firewall/mangle/enable", "=.id="+tu[".id"])
	if por() != "ether2" {
		t.Fatal("preparo da guarda")
	}
	time.Sleep(tempoGuarda)
	if d = ver("guarda"); !d.Desvio.Parado || d.Desvio.Tudo || por() != "ether1" {
		t.Fatal("a guarda não desfez")
	}
	if err := linksRouterOS(a, "mikrotik_links_fim", nil); err != nil {
		t.Fatal(err)
	}
	for _, r := range rotas {
		if n := contar(r); n != antes[r] {
			t.Errorf("sobrou algo em %s: %d, antes %d", r, n, antes[r])
		}
	}
	// Roteador com regras próprias: não mexe.
	_ = m.somar("/ip/firewall/mangle", "=chain=prerouting", "=action=mark-connection", "=new-connection-mark=cliente", "=comment=do cliente")
	if err := linksRouterOS(a, "mikrotik_usar_link", map[string]string{"interface": "ether2"}); err == nil || !strings.Contains(err.Error(), "Não mexi em nada") {
		t.Fatal("deveria recusar:", err)
	}
}

// Prepara o roteador do teste, como ele vem num cliente com dois links.
func TestPrepararRouterOS(t *testing.T) {
	if os.Getenv("SJ_ROUTEROS_PREPARA") == "" {
		t.Skip("só no CI")
	}
	var m *routeros
	var err error
	for range 60 {
		if m, _, err = abrirRouterOS(Alvo{IP: "127.0.0.1", IntPorta: 18728, Usuario: "admin"}); err == nil {
			break
		}
		time.Sleep(3 * time.Second)
	}
	if err != nil {
		t.Fatal(err)
	}
	defer m.c.Close()
	for _, c := range [][]string{
		{"/ip/address/add", "=address=192.168.88.1/24", "=interface=ether3"},
		{"/ip/dhcp-client/add", "=interface=ether2", "=default-route-distance=5", "=add-default-route=yes", "=use-peer-dns=no"},
		{"/ip/dns/set", "=servers=1.1.1.1", "=allow-remote-requests=yes"},
		{"/ip/firewall/filter/add", "=chain=forward", "=action=fasttrack-connection", "=connection-state=established,related"},
		{"/ip/firewall/filter/add", "=chain=forward", "=action=accept", "=connection-state=established,related"},
		{"/ip/firewall/nat/add", "=chain=srcnat", "=action=masquerade", "=out-interface=ether1"},
		{"/ip/firewall/nat/add", "=chain=srcnat", "=action=masquerade", "=out-interface=ether2"},
	} {
		if _, err := m.executar(c...); err != nil {
			t.Fatal(c[0], err)
		}
	}
	time.Sleep(8 * time.Second)
	r, _ := m.executar("/ip/route/print")
	v, _ := m.um("/system/resource")
	t.Log(v["version"], r)
}
