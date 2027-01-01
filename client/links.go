package main

import (
	"encoding/json"
	"errors"
	"fmt"
	"net/http"
	"net/netip"
	"regexp"
	"slices"
	"strconv"
	"strings"
	"time"
)

// Um link de internet do roteador, no mesmo formato para as três marcas.
type Link struct {
	Nome      string `json:"nome"` // o que o técnico reconhece
	ID        string `json:"id"`   // interface no MikroTik, gateway no OPNsense e no pfSense
	Gateway   string `json:"gateway,omitempty"`
	OK        bool   `json:"ok"`
	Uso       bool   `json:"uso"`
	Principal bool   `json:"principal"` // o que o próprio roteador prefere
}

// Desvio de tráfego montado pelo painel no MikroTik.
type Desvio struct {
	Reserva string `json:"reserva"`
	Excesso bool   `json:"excesso"` // regra dos 90% configurada
	Agora   bool   `json:"agora"`   // e desviando neste momento
	Tudo    bool   `json:"tudo"`    // técnico mandou tudo para o reserva
	Parado  bool   `json:"parado"`  // o reserva caiu ou o roteador desfez sozinho
	Sites   int    `json:"sites"`   // endereços reconhecidos agora
}

const (
	marcaLink  = "SJ-LINK"
	marcaCon   = "SJ-L2"
	guardaLink = "SJ-LINK-VOLTA"
	// Só para saber se o link reserva tem internet.
	alvoTeste = "149.112.112.11"
)

// Trocados nos testes.
var (
	cicloLinks  = 30 // segundos entre medições no roteador
	tempoGuarda = 4 * time.Minute
	testarSaida = saidaDoPainel
	esperaRegra = 3 * time.Second // o RouterOS aplica regra nova com atraso
)

// Conexão nova até o painel: prova que esta máquina continua com internet.
func saidaDoPainel() error {
	c, err := lerConfig()
	if err != nil {
		return err
	}
	return testarURL(c.Servidor + "/up")
}

func testarURL(u string) error {
	var err error
	for range 3 {
		h := &http.Client{Timeout: 10 * time.Second, Transport: &http.Transport{DisableKeepAlives: true}}
		var r *http.Response
		if r, err = h.Get(u); err == nil {
			r.Body.Close()
			if r.StatusCode < 500 {
				return nil
			}
			err = fmt.Errorf("resposta %d", r.StatusCode)
		}
		time.Sleep(2 * time.Second)
	}
	return err
}

// ---------- MikroTik: leitura ----------

func versaoROS(s string) (int, int) {
	p := strings.SplitN(strings.Fields(s + " ")[0], ".", 3)
	a, _ := strconv.Atoi(p[0])
	b := 0
	if len(p) > 1 {
		b = int(num(regexp.MustCompile(`^\d+`).FindString(p[1])))
	}
	return a, b
}

type linkROS struct {
	Link
	distancia int
	proximo   string // gateway real, com a interface: 1.2.3.4%ether2 ou pppoe-out1
	dhcp      bool
}

// Rotas padrão da tabela principal, mais os clientes DHCP e PPPoE que estão sem rota por terem caído.
func (m *routeros) links() ([]linkROS, error) {
	rotas, err := m.executar("/ip/route/print", "?dst-address=0.0.0.0/0")
	if err != nil {
		return nil, err
	}
	nomes := map[string]string{}
	if l, err := m.executar("/interface/print", "=.proplist=name,comment"); err == nil {
		for _, x := range l {
			nomes[x["name"]] = x["comment"]
		}
	}
	por := map[string]*linkROS{}
	for _, r := range rotas {
		if t := r["routing-table"]; t != "" && t != "main" || r["routing-mark"] != "" || simROS(r["disabled"]) || strings.HasPrefix(r["comment"], marcaLink) {
			continue
		}
		gw, prox := r["gateway"], r["immediate-gw"]
		_, ifc, ok := strings.Cut(prox, "%")
		if !ok {
			ifc = prox
			if _, via, ok := strings.Cut(r["gateway-status"], " via "); ok { // RouterOS 6
				ifc = strings.Fields(via + " ")[0]
			} else if ifc == "" {
				_, ifc, _ = strings.Cut(gw, "%")
			}
		}
		if _, existe := nomes[ifc]; !existe {
			if _, existe = nomes[gw]; !existe {
				ifc = gw // gateway fixo fora do ar: só se sabe o endereço
			} else {
				ifc = gw
			}
		}
		d := int(num(r["distance"]))
		ativa := simROS(r["active"])
		x := linkROS{Link: Link{ID: ifc, Gateway: gw, OK: !simROS(r["inactive"]) && (ativa || prox != "" || r["gateway-status"] != ""), Uso: ativa}, distancia: d, proximo: prox}
		if a := por[ifc]; a == nil || x.Uso && !a.Uso || x.Uso == a.Uso && d < a.distancia {
			por[ifc] = &x
		}
	}
	if l, err := m.executar("/ip/dhcp-client/print"); err == nil {
		for _, x := range l {
			if simROS(x["disabled"]) || x["add-default-route"] == "no" || x["add-default-route"] == "false" {
				continue
			}
			if por[x["interface"]] == nil {
				por[x["interface"]] = &linkROS{Link: Link{ID: x["interface"]}, distancia: max(1, int(num(x["default-route-distance"])))}
			}
			por[x["interface"]].dhcp = true
		}
	}
	for _, t := range []string{"pppoe-client", "lte"} {
		l, err := m.executar("/interface/" + t + "/print")
		if err != nil {
			continue
		}
		for _, x := range l {
			if t == "pppoe-client" && !simROS(x["disabled"]) && simROS(x["add-default-route"]) && por[x["name"]] == nil {
				por[x["name"]] = &linkROS{Link: Link{ID: x["name"]}, distancia: max(1, int(num(x["default-route-distance"])))}
			}
		}
	}
	r := []linkROS{}
	for k, x := range por {
		x.Nome = k
		if nomes[k] != "" {
			x.Nome = nomes[k] + " (" + k + ")"
		}
		r = append(r, *x)
	}
	slices.SortFunc(r, func(a, b linkROS) int {
		if a.distancia != b.distancia {
			return a.distancia - b.distancia
		}
		return strings.Compare(a.ID, b.ID)
	})
	if len(r) > 0 {
		r[0].Principal = true
	}
	return r, nil
}

func (m *routeros) nossos(rota string) ([]map[string]string, error) {
	p := "=.proplist=.id,comment,disabled,gateway"
	if rota == "/system/scheduler" || rota == "/system/script" || rota == "/routing/table" || rota == "/interface/list" {
		p = "=.proplist=.id,name"
	}
	l, err := m.executar(rota+"/print", p)
	return slices.DeleteFunc(l, func(x map[string]string) bool {
		return !strings.HasPrefix(x["comment"], marcaLink) && !strings.HasPrefix(x["name"], marcaLink) && x["name"] != marcaCon
	}), err
}

func lerLinksROS(m *routeros, d *Dados) {
	l, err := m.links()
	if err != nil {
		return
	}
	d.Links = []Link{}
	for _, x := range l {
		d.Links = append(d.Links, x.Link)
	}
	regras, err := m.nossos("/ip/firewall/mangle")
	if err != nil || len(regras) == 0 {
		return
	}
	v := &Desvio{}
	rota := false
	for _, x := range regras {
		lig := !simROS(x["disabled"])
		switch t := x["comment"]; {
		case strings.HasPrefix(t, marcaLink+" rota "):
			v.Reserva, rota = strings.TrimPrefix(t, marcaLink+" rota "), lig
		case t == marcaLink+" excesso":
			v.Excesso, v.Agora = true, lig
		case t == marcaLink+" tudo":
			v.Tudo = lig
		}
	}
	v.Parado = !rota
	if r, err := m.nossos("/ip/route"); err == nil {
		for _, x := range r {
			if x["comment"] == marcaLink+" reserva" && simROS(x["disabled"]) {
				v.Parado = true
			}
		}
	}
	if s, err := m.executar("/ip/firewall/address-list/print", "?list=SJ-PESADOS", "=.proplist=.id"); err == nil {
		v.Sites = len(s)
	}
	d.Desvio = v
	no := slices.IndexFunc(d.Links, func(l Link) bool { return l.ID == v.Reserva && l.OK })
	if v.Tudo && !v.Parado && no >= 0 {
		for i := range d.Links {
			d.Links[i].Uso = d.Links[i].ID == v.Reserva
		}
	}
}

// ---------- MikroTik: mudança ----------

type pedidoLinks struct {
	reserva             string
	excesso             bool
	down, up            float64 // Mbps do link principal
	liga, volta         int     // %
	pcs, pesados, fixos []string
}

func campos(s string) []string {
	return strings.FieldsFunc(s, func(r rune) bool { return r == ',' || r == ' ' || r == '\n' || r == ';' })
}

var reSite = regexp.MustCompile(`^([a-z0-9_-]{1,63}\.)+[a-z0-9-]{2,63}$`)
var reInterface = regexp.MustCompile(`^[\p{L}\p{N}_.@/ +-]{1,60}$`)

func lerPedidoLinks(par map[string]string) (p pedidoLinks, err error) {
	p = pedidoLinks{reserva: par["interface"], excesso: true, pcs: campos(par["pcs"]), pesados: campos(par["pesados"]), fixos: campos(par["fixos"])}
	p.down, _ = strconv.ParseFloat(par["down"], 64)
	p.up, _ = strconv.ParseFloat(par["up"], 64)
	p.liga, _ = strconv.Atoi(par["liga"])
	p.volta, _ = strconv.Atoi(par["volta"])
	if p.down < 1 || p.up < 1 || p.liga < 10 || p.liga > 100 || p.volta < 5 || p.volta >= p.liga {
		return p, errors.New("velocidade ou porcentagem inválida")
	}
	for _, s := range append(slices.Clone(p.pesados), p.fixos...) {
		if !reSite.MatchString(s) {
			return p, fmt.Errorf("site inválido: %s", s)
		}
	}
	for _, s := range p.pcs {
		if _, e := netip.ParseAddr(s); e != nil {
			if _, e = netip.ParsePrefix(s); e != nil {
				return p, fmt.Errorf("IP inválido: %s", s)
			}
		}
	}
	if len(p.pcs) == 0 && len(p.pesados) == 0 {
		return p, errors.New("escolha o que pode ir para o outro link")
	}
	return p, nil
}

// O roteador faz tudo sozinho: mede, desvia, volta e confere o reserva, mesmo sem o painel.
// Roda em laço, com o estado em variáveis locais: as globais exigiriam permissão total no roteador,
// e guardar em comentário gastaria a memória dele a cada medição.
// "vez" identifica a montagem: o laço antigo termina sozinho quando ela muda.
func scriptLinks(vez, principal string, r linkROS, p pedidoLinks) string {
	l := []string{
		`:local alto 0; :local baixo 0; :local fora 0`,
		`:while (true) do={`,
		`:local rt [/ip route find comment="` + marcaLink + ` reserva"]; :local tt [/ip route find comment="` + marcaLink + ` teste"]`,
		`:if (([:len $rt]=0) || ([:len [/system scheduler find comment="` + vez + `"]]=0)) do={:error "fim"}`,
	}
	ler := func(n string) string {
		return `:local rx` + n + ` [/interface get [find name="` + principal + `"] rx-byte]; :local tx` + n + ` [/interface get [find name="` + principal + `"] tx-byte]`
	}
	espera := fmt.Sprintf(`:delay %ds`, cicloLinks)
	if p.excesso {
		l = append(l, ler("a"), espera, ler("b"))
	} else {
		l = append(l, espera)
	}
	if r.dhcp {
		// O provedor pode trocar o gateway.
		l = append(l, `:local g [/ip dhcp-client get [find interface="`+r.ID+`"] gateway]`,
			`:if ([:len [:tostr $g]]>6) do={:local n ([:tostr $g]."%`+r.ID+`"); :if ([:tostr [/ip route get $tt gateway]]!=$n) do={/ip route set $rt gateway=$n; /ip route set $tt gateway=$n}}`)
	}
	l = append(l,
		`:local ok false`,
		`:do {:if ([/ping `+alvoTeste+` count=2]>0) do={:set ok true}} on-error={}`,
		`:if (!$ok) do={:do {:resolve "www.google.com" server=`+alvoTeste+`; :set ok true} on-error={}}`,
		`:if ($ok) do={:set fora 0} else={:set fora ($fora+1)}`,
		`:if ($fora>1) do={:if (![/ip route get $rt disabled]) do={/ip route disable $rt; :log warning "`+marcaLink+`: reserva sem internet, tudo no principal"}}`,
		`:if ($ok && [/ip route get $rt disabled]) do={/ip route enable $rt; :log warning "`+marcaLink+`: reserva voltou"}`)
	if p.excesso {
		bytes := func(mbps float64, pc int) string {
			return strconv.FormatInt(int64(mbps*1e6/8*float64(cicloLinks)*float64(pc)/100), 10)
		}
		l = append(l,
			`:local ex [/ip firewall mangle find comment="`+marcaLink+` excesso"]`,
			`:local dr ($rxb-$rxa); :local dt ($txb-$txa)`,
			// Negativo: o contador zerou porque o link reconectou.
			`:if (($dr>=0) && ($dt>=0)) do={`,
			`:if (($dr>`+bytes(p.down, p.liga)+`) || ($dt>`+bytes(p.up, p.liga)+`)) do={:set alto ($alto+1)} else={:set alto 0}`,
			`:if (($dr<`+bytes(p.down, p.volta)+`) && ($dt<`+bytes(p.up, p.volta)+`)) do={:set baixo ($baixo+1)} else={:set baixo 0}`,
			`}`,
			`:local lig (![/ip firewall mangle get $ex disabled])`,
			`:if (($alto>=4) && ($fora=0) && (!$lig)) do={/ip firewall mangle enable $ex; :log warning "`+marcaLink+`: principal cheio, desviando"}`,
			`:if ((($baixo>=20) || ($fora>1)) && $lig) do={/ip firewall mangle disable $ex; :log warning "`+marcaLink+`: desvio encerrado"}`)
	}
	return strings.Join(append(l, `}`), "\r\n")
}

// Liga o laço, e liga de novo se ele parar ou o roteador reiniciar.
const agendaLinks = `:if ([:len [/system script job find script="` + marcaLink + `"]]=0) do={/system script run ` + marcaLink + `}`

func (m *routeros) somar(rota string, a ...string) error {
	_, err := m.executar(append([]string{rota + "/add"}, a...)...)
	if err != nil {
		return fmt.Errorf("%s: %w", rota, err)
	}
	return nil
}

func (m *routeros) limparLinks() error {
	var erros error
	for _, r := range []string{"/system/scheduler", "/system/script", "/ip/firewall/mangle", "/ip/firewall/nat", "/ip/firewall/filter", "/ip/route", "/routing/table", "/ip/dns/static", "/ip/firewall/address-list", "/interface/list/member", "/interface/list"} {
		l, err := m.nossos(r)
		if err != nil {
			erros = errors.Join(erros, err)
			continue
		}
		for _, x := range l {
			if _, err := m.executar(r+"/remove", "=.id="+x[".id"]); err != nil && !strings.Contains(err.Error(), "no such item") {
				erros = errors.Join(erros, fmt.Errorf("%s: %w", r, err))
			}
		}
	}
	// Endereços que o DNS pôs nas listas: sairiam sozinhos, mas só quando vencessem.
	for _, n := range []string{"SJ-PESADOS", "SJ-FIXOS"} {
		if l, err := m.executar("/ip/firewall/address-list/print", "?list="+n, "=.proplist=.id"); err == nil {
			for _, x := range l {
				_, _ = m.executar("/ip/firewall/address-list/remove", "=.id="+x[".id"])
			}
		}
	}
	return erros
}

// Se este programa sumir no meio, o próprio roteador desliga o desvio.
func (m *routeros) armarGuarda() error {
	if err := m.remover("/system/scheduler", "?name="+guardaLink); err != nil {
		return err
	}
	return m.somar("/system/scheduler", "=name="+guardaLink, fmt.Sprintf("=interval=%ds", int(tempoGuarda.Seconds())), "=policy=read,write,test",
		`=on-event=/ip firewall mangle disable [find comment~"^`+marcaLink+`"]; /system scheduler remove [find name="`+marcaLink+`"]; :log error "`+marcaLink+`: sem confirmacao, desvio desfeito"; /system scheduler remove [find name="`+guardaLink+`"]`)
}

// Recusa o que não dá para mexer com segurança.
func (m *routeros) conferirAntes(reserva string) (pri, res linkROS, err error) {
	v, err := m.um("/system/resource")
	if err != nil {
		return
	}
	if a, b := versaoROS(v["version"]); a < 7 || a == 7 && b < 12 {
		err = errors.New("precisa do RouterOS 7.12 ou mais novo; este usa o " + v["version"])
		return
	}
	l, err := m.links()
	if err != nil {
		return
	}
	usos := 0
	for _, x := range l {
		if x.Principal {
			pri = x
		}
		if x.ID == reserva {
			res = x
		}
		if x.Uso {
			usos++
		}
	}
	switch {
	case res.ID == "" || pri.ID == res.ID:
		err = errors.New("link não encontrado, ou já é o principal")
	case usos > 1:
		err = errors.New("este roteador já divide a internet entre dois links. Não mexi em nada")
	case !reInterface.MatchString(pri.ID) || !reInterface.MatchString(res.ID):
		err = errors.New("nome de interface com caracteres que não posso usar")
	case !res.OK || res.proximo == "":
		err = errors.New("o link " + res.Nome + " está fora do ar")
	}
	if err != nil {
		return
	}
	mg, err := m.executar("/ip/firewall/mangle/print", "=.proplist=action,comment,disabled")
	if err != nil {
		return
	}
	for _, x := range mg {
		if (x["action"] == "mark-routing" || x["action"] == "mark-connection" || x["action"] == "route") && !simROS(x["disabled"]) && !strings.HasPrefix(x["comment"], marcaLink) {
			err = errors.New("este roteador já tem regras próprias de desvio ou prioridade (mangle). Não mexi em nada: aqui é melhor ajustar à mão")
			return
		}
	}
	if rr, e := m.executar("/routing/rule/print", "=.proplist=.id,disabled"); e == nil {
		for _, x := range rr {
			if !simROS(x["disabled"]) {
				err = errors.New("este roteador já tem regras próprias de rota. Não mexi em nada: aqui é melhor ajustar à mão")
				return
			}
		}
	}
	return
}

func (m *routeros) montarLinks(vez string, pri, res linkROS, p pedidoLinks) error {
	c := func(s string) string { return "=comment=" + marcaLink + " " + s }
	gw := res.proximo
	passos := [][]string{
		{"/interface/list", "=name=" + marcaLink + "-WAN"},
		{"/interface/list/member", "=list=" + marcaLink + "-WAN", "=interface=" + res.ID, c("wan")},
	}
	outros, err := m.links()
	if err != nil {
		return err
	}
	for _, x := range outros {
		if x.ID != res.ID && reInterface.MatchString(x.ID) {
			if _, e := netip.ParseAddr(x.ID); e != nil {
				passos = append(passos, []string{"/interface/list/member", "=list=" + marcaLink + "-WAN", "=interface=" + x.ID, c("wan")})
			}
		}
	}
	for _, r := range []string{"10.0.0.0/8", "172.16.0.0/12", "192.168.0.0/16", "100.64.0.0/10", "169.254.0.0/16", "224.0.0.0/3"} {
		passos = append(passos, []string{"/ip/firewall/address-list", "=list=SJ-LOCAIS", "=address=" + r, c("local")})
	}
	for _, x := range p.pcs {
		passos = append(passos, []string{"/ip/firewall/address-list", "=list=SJ-PCS", "=address=" + x, c("pc")})
	}
	passos = append(passos,
		[]string{"/routing/table", "=name=" + marcaCon, "=fib="},
		[]string{"/ip/route", "=dst-address=0.0.0.0/0", "=gateway=" + gw, "=routing-table=" + marcaCon, "=distance=1", c("reserva")},
		// Se o reserva cair, o que foi desviado volta pelo principal.
		[]string{"/ip/route", "=dst-address=" + alvoTeste + "/32", "=gateway=" + gw, "=distance=1", c("teste")},
		// Sem isto, com o reserva fora do ar o teste sairia pelo principal e passaria.
		[]string{"/ip/route", "=dst-address=" + alvoTeste + "/32", "=blackhole=", "=distance=2", c("muro")},
	)
	if pri.proximo != "" {
		passos = append(passos, []string{"/ip/route", "=dst-address=0.0.0.0/0", "=gateway=" + pri.proximo, "=routing-table=" + marcaCon, "=distance=2", c("volta")})
	}
	lan := "=in-interface-list=!" + marcaLink + "-WAN"
	nova := []string{"=connection-state=new", "=connection-mark=no-mark", lan, "=dst-address-type=!local"}
	if p.excesso {
		existem := map[string]bool{}
		st, err := m.executar("/ip/dns/static/print", "=.proplist=name")
		if err != nil {
			return err
		}
		for _, x := range st {
			existem[x["name"]] = true
		}
		for lista, l := range map[string][]string{"SJ-FIXOS": p.fixos, "SJ-PESADOS": p.pesados} {
			for _, s := range l {
				// Nome já tratado no roteador (bloqueio, por exemplo) continua como está.
				if !existem[s] {
					existem[s] = true
					passos = append(passos, []string{"/ip/dns/static", "=name=" + s, "=type=FWD", "=forward-to=1.1.1.1", "=match-subdomain=yes", "=address-list=" + lista, c("site")})
				}
			}
		}
		g := []string{"/ip/firewall/mangle", "=chain=" + marcaLink}
		passos = append(passos,
			append(slices.Clone(g), "=action=return", "=dst-address-list=SJ-LOCAIS", c("regra")),
			append(slices.Clone(g), "=action=return", "=dst-address-list=SJ-FIXOS", c("regra")),
			append(slices.Clone(g), "=action=return", "=protocol=udp", "=dst-port=500,1194,1701,4500,5060,5061,51820", c("regra")),
			append(slices.Clone(g), "=action=return", "=protocol=tcp", "=dst-port=1194,1723,3389,5060,5061", c("regra")),
			append(slices.Clone(g), "=action=mark-connection", "=new-connection-mark="+marcaCon, "=passthrough=yes", "=connection-mark=no-mark", "=dst-address-list=SJ-PESADOS", c("regra")),
			append(slices.Clone(g), "=action=mark-connection", "=new-connection-mark="+marcaCon, "=passthrough=yes", "=connection-mark=no-mark", "=src-address-list=SJ-PCS", c("regra")),
			append([]string{"/ip/firewall/mangle", "=chain=prerouting", "=action=jump", "=jump-target=" + marcaLink, "=disabled=yes", c("excesso")}, nova...))
	}
	passos = append(passos,
		append([]string{"/ip/firewall/mangle", "=chain=prerouting", "=action=mark-connection", "=new-connection-mark=" + marcaCon, "=passthrough=yes", "=dst-address-list=!SJ-LOCAIS", "=disabled=yes", c("tudo")}, nova...),
		[]string{"/ip/firewall/mangle", "=chain=prerouting", "=action=mark-routing", "=new-routing-mark=" + marcaCon, "=passthrough=yes", "=connection-mark=" + marcaCon, lan, c("rota " + res.ID)})
	// O fasttrack ignora o desvio: as conexões desviadas passam antes dele.
	ft, err := m.executar("/ip/firewall/filter/print", "?action=fasttrack-connection")
	if err != nil {
		return err
	}
	for _, x := range ft {
		if !simROS(x["dynamic"]) {
			passos = append(passos, []string{"/ip/firewall/filter", "=chain=" + x["chain"], "=action=accept", "=connection-state=established,related", "=connection-mark=" + marcaCon, "=place-before=" + x[".id"], c("sem fasttrack")})
		}
	}
	nat := []string{"/ip/firewall/nat", "=chain=srcnat", "=action=masquerade", "=out-interface=" + res.ID, "=connection-mark=" + marcaCon, "=ipsec-policy=out,none", c("nat")}
	if n, err := m.executar("/ip/firewall/nat/print", "?chain=srcnat", "=.proplist=.id,dynamic"); err == nil {
		for _, x := range n {
			if !simROS(x["dynamic"]) {
				nat = append(nat, "=place-before="+x[".id"])
				break
			}
		}
	}
	passos = append(passos, nat,
		[]string{"/system/script", "=name=" + marcaLink, "=policy=read,write,test", "=source=" + scriptLinks(vez, pri.ID, res, p)})
	for _, x := range passos {
		if err := m.somar(x[0], x[1:]...); err != nil {
			if strings.Contains(err.Error(), "permission") {
				return errors.New("o usuário do painel neste MikroTik precisa das permissões read, write, test e api")
			}
			return err
		}
	}
	return nil
}

// Desvia só esta máquina e prova que o link reserva leva até o painel.
func (m *routeros) provarReserva() error {
	eu, _, _ := strings.Cut(m.c.LocalAddr().String(), ":")
	rota, err := m.nossos("/ip/firewall/mangle")
	if err != nil {
		return err
	}
	antes := ""
	for _, x := range rota {
		if strings.HasPrefix(x["comment"], marcaLink+" rota ") {
			antes = x[".id"]
		}
	}
	if err := m.somar("/ip/firewall/mangle", "=chain=prerouting", "=action=mark-connection", "=new-connection-mark="+marcaCon, "=passthrough=yes", "=connection-state=new", "=connection-mark=no-mark", "=src-address="+eu, "=dst-address-type=!local", "=dst-address-list=!SJ-LOCAIS", "=place-before="+antes, "=comment="+marcaLink+" prova"); err != nil {
		return err
	}
	time.Sleep(esperaRegra)
	falha := testarSaida()
	// Os contadores do roteador demoram um pouco a aparecer.
	var n, nat map[string]string
	for range 6 {
		n, err = m.um("/ip/firewall/mangle", "=stats=", "?comment="+marcaLink+" prova")
		nat, _ = m.um("/ip/firewall/nat", "=stats=", "?comment="+marcaLink+" nat")
		if err != nil || num(n["packets"]) > 0 && num(nat["packets"]) > 0 {
			break
		}
		time.Sleep(time.Second)
	}
	if e := m.remover("/ip/firewall/mangle", "?comment="+marcaLink+" prova"); e != nil {
		return e
	}
	switch {
	case err != nil:
		return err
	case num(n["packets"]) == 0:
		return errors.New("esta máquina não sai para a internet por este roteador, então não consegui testar o link")
	case falha != nil:
		return fmt.Errorf("o link reserva não chegou até o painel: %w", falha)
	case num(nat["packets"]) == 0:
		return errors.New("o teste não saiu pelo link reserva")
	}
	return nil
}

func (m *routeros) desvioDe() (reserva string, excesso bool) {
	l, _ := m.nossos("/ip/firewall/mangle")
	for _, x := range l {
		if r, ok := strings.CutPrefix(x["comment"], marcaLink+" rota "); ok {
			reserva = r
		}
		excesso = excesso || x["comment"] == marcaLink+" excesso"
	}
	return
}

func (m *routeros) instalarLinks(p pedidoLinks) error {
	pri, res, err := m.conferirAntes(p.reserva)
	if err != nil {
		return err
	}
	if err := m.limparLinks(); err != nil {
		return err
	}
	desfaz := func(e error) error {
		if x := m.limparLinks(); x != nil {
			return fmt.Errorf("%w. E não consegui desfazer tudo: %v", e, x)
		}
		return fmt.Errorf("%w. Desfiz tudo", e)
	}
	if err := m.armarGuarda(); err != nil {
		return desfaz(err)
	}
	vez := fmt.Sprintf("%s %d", marcaLink, time.Now().UnixNano())
	if err := m.montarLinks(vez, pri, res, p); err != nil {
		return desfaz(err)
	}
	if err := m.provarReserva(); err != nil {
		return desfaz(err)
	}
	if err := m.somar("/system/scheduler", "=name="+marcaLink, "=comment="+vez, fmt.Sprintf("=interval=%ds", cicloLinks), "=policy=read,write,test", "=on-event="+agendaLinks); err != nil {
		return desfaz(err)
	}
	return nil
}

func linksRouterOS(a Alvo, tipo string, par map[string]string) error {
	m, _, err := abrirRouterOS(a)
	if err != nil {
		return err
	}
	defer m.c.Close()
	switch tipo {
	case "mikrotik_links_fim":
		return m.limparLinks()
	case "mikrotik_balancear":
		p, err := lerPedidoLinks(par)
		if err != nil {
			return err
		}
		if err := m.instalarLinks(p); err != nil {
			return err
		}
		return m.remover("/system/scheduler", "?name="+guardaLink)
	case "mikrotik_usar_link":
		reserva, excesso := m.desvioDe()
		tudo := func(l string) error {
			x, err := m.um("/ip/firewall/mangle", "?comment="+marcaLink+" tudo")
			if err != nil || x == nil {
				return errors.Join(errors.New("regra não encontrada"), err)
			}
			_, err = m.executar("/ip/firewall/mangle/"+l, "=.id="+x[".id"])
			return err
		}
		if par["principal"] == "1" {
			if reserva == "" {
				return nil
			}
			return tudo("disable") // o que já está aberto termina no reserva
		}
		if reserva != par["interface"] {
			if excesso {
				return errors.New("o balanceamento está montado com outro link. Remova antes")
			}
			if err := m.instalarLinks(pedidoLinks{reserva: par["interface"]}); err != nil {
				return err
			}
		} else {
			if err := m.armarGuarda(); err != nil {
				return err
			}
			if err := m.provarReserva(); err != nil {
				return errors.Join(err, m.remover("/system/scheduler", "?name="+guardaLink))
			}
		}
		if err := tudo("enable"); err != nil {
			return err
		}
		time.Sleep(esperaRegra)
		if err := testarSaida(); err != nil {
			_ = tudo("disable")
			return errors.Join(fmt.Errorf("sem internet pelo outro link, voltei ao anterior: %w", err), m.remover("/system/scheduler", "?name="+guardaLink))
		}
		return m.remover("/system/scheduler", "?name="+guardaLink)
	}
	return errors.New("ação desconhecida")
}

// ---------- OPNsense ----------

type gwOPN struct {
	x    map[string]any
	nome string
	prio int
	uso  bool
}

var reTunel = regexp.MustCompile(`^(ovpn|wg|gif|gre|ipsec|lo|enc|tun)`)

func (o *opnsense) gateways() ([]gwOPN, error) {
	var r struct {
		Rows []map[string]any `json:"rows"`
	}
	if err := o.ler("POST", "/api/routing/settings/searchGateway", `{"current":1,"rowCount":-1,"sort":{},"searchPhrase":""}`, &r); err != nil {
		return nil, err
	}
	l := []gwOPN{}
	for _, x := range r.Rows {
		sim := func(k string) bool { return x[k] == true || texto(x[k]) == "1" }
		if texto(x["ipprotocol"]) != "inet" || sim("disabled") || sim("defunct") || sim("is_loopback") || reTunel.MatchString(texto(x["if"])) || texto(x["if"]) == "" {
			continue
		}
		p := int(valor(x["priority"]))
		l = append(l, gwOPN{x, texto(x["name"]), p, x["defaultgw"] == true})
	}
	return l, nil
}

func lerLinksOPN(o *opnsense, d *Dados) {
	l, err := o.gateways()
	if err != nil {
		return
	}
	d.Links = []Link{}
	melhor := -1
	for i, g := range l {
		n := texto(g.x["interface_descr"])
		if n == "" {
			n = g.nome
		} else {
			n += " (" + g.nome + ")"
		}
		st := strings.ToLower(texto(g.x["label_class"]))
		d.Links = append(d.Links, Link{Nome: cortar(n, 100), ID: cortar(g.nome, 60), Gateway: cortar(texto(g.x["gateway"]), 60), OK: !strings.Contains(st, "danger"), Uso: g.uso})
		if melhor < 0 || g.antes(l[melhor]) {
			melhor = i
		}
	}
	if melhor >= 0 {
		d.Links[melhor].Principal = true
	}
}

// Ordem do OPNsense: primeiro os marcados como "upstream", depois a menor prioridade.
func (g gwOPN) antes(b gwOPN) bool {
	if g.x["upstream"] == true != (b.x["upstream"] == true) {
		return g.x["upstream"] == true
	}
	return g.prio < b.prio
}

func (o *opnsense) ajustarGateway(g gwOPN, prio int, upstream bool) error {
	up := map[bool]string{true: "1", false: "0"}[upstream]
	n := map[string]string{"priority": strconv.Itoa(prio), "defaultgw": up}
	id := texto(g.x["uuid"])
	if id == "" || id == g.nome {
		// Gateway automático (DHCP ou PPPoE) que nunca foi salvo: nasce com os mesmos dados.
		id = g.nome
		for _, k := range []string{"name", "descr", "interface", "ipprotocol", "weight", "monitor_disable"} {
			if v, ok := g.x[k].(string); ok && v != "" {
				n[k] = v
			}
		}
	}
	b, _ := json.Marshal(map[string]any{"gateway_item": n})
	var r map[string]any
	if err := o.ler("POST", "/api/routing/settings/setGateway/"+id, string(b), &r); err != nil {
		return err
	}
	if texto(r["result"]) != "saved" {
		return fmt.Errorf("o OPNsense não aceitou a mudança em %s", g.nome)
	}
	return nil
}

func linksOPNsense(a Alvo, alvo string) error {
	o, tr := clienteOPNsense(a)
	defer tr.CloseIdleConnections()
	l, err := o.gateways()
	if err != nil {
		return err
	}
	var novo, atual *gwOPN
	for i := range l {
		if l[i].nome == alvo {
			novo = &l[i]
		}
		if atual == nil || l[i].antes(*atual) {
			atual = &l[i]
		}
	}
	if novo == nil {
		return errors.New("link não encontrado no OPNsense")
	}
	if novo == atual {
		return nil
	}
	pn, pa := atual.prio, novo.prio
	if pa <= pn {
		pa = pn + 1
		if pa > 255 {
			pn, pa = 254, 255
		}
	}
	un, ua := atual.x["upstream"] == true || novo.x["upstream"] == true, atual.x["upstream"] == true
	aplicar := func() error {
		var r map[string]any
		if err := o.ler("POST", "/api/routing/settings/reconfigure", "{}", &r); err != nil {
			return err
		}
		if texto(r["status"]) != "ok" {
			return errors.New("o OPNsense não aplicou a mudança")
		}
		return nil
	}
	err = o.ajustarGateway(*novo, pn, un)
	if err == nil {
		err = o.ajustarGateway(*atual, pa, ua)
	}
	if err == nil {
		err = aplicar()
	}
	if err == nil {
		time.Sleep(esperaOPN)
		if err = testarSaida(); err != nil {
			err = fmt.Errorf("sem internet pelo outro link: %w", err)
		}
	}
	if err == nil {
		var d []gwOPN
		if d, err = o.gateways(); err == nil {
			for _, g := range d {
				if g.nome == alvo && !g.uso {
					err = errors.New("o OPNsense continuou no link anterior. Confira se ele está no ar e a opção de troca de gateway")
				}
			}
		}
	}
	if err == nil {
		return nil
	}
	// Lê de novo: o gateway automático agora tem identificação própria.
	depois, e := o.gateways()
	if e == nil {
		for _, g := range depois {
			switch g.nome {
			case novo.nome:
				e = errors.Join(e, o.ajustarGateway(g, novo.prio, novo.x["upstream"] == true))
			case atual.nome:
				e = errors.Join(e, o.ajustarGateway(g, atual.prio, atual.x["upstream"] == true))
			}
		}
		e = errors.Join(e, aplicar())
	}
	if e != nil {
		return fmt.Errorf("%w. E não consegui voltar: %v", err, e)
	}
	return fmt.Errorf("%w. Voltei ao anterior", err)
}

var esperaOPN = 5 * time.Second

// ---------- pfSense ----------

var reGateway = regexp.MustCompile(`^[A-Za-z0-9_-]{1,32}$`)

func linksPFSense(a Alvo, alvo string) error {
	if !reGateway.MatchString(alvo) {
		return errors.New("nome de link inválido")
	}
	trocar := func(n string) error {
		b, _, err := pedirPFSense(a, "link "+n, 64<<10)
		if err != nil {
			return err
		}
		var r struct {
			OK   bool   `json:"ok"`
			Erro string `json:"erro"`
		}
		_, j, ok := strings.Cut(string(b), "SJ1")
		if !ok || json.Unmarshal([]byte(j), &r) != nil {
			return errors.New("o pfSense respondeu algo inesperado; cole de novo a linha da chave mostrada no painel")
		}
		if !r.OK {
			return errors.New(r.Erro)
		}
		return nil
	}
	d, _, _, err := coletarPFSense(a)
	if err != nil {
		return err
	}
	antes := ""
	for _, l := range d.Links {
		if l.Principal {
			antes = l.ID
		}
	}
	if antes == "" {
		return errors.New("a linha da chave neste pfSense é antiga; cole de novo a que o painel mostra")
	}
	if antes == alvo {
		return nil
	}
	if err := trocar(alvo); err != nil {
		return err
	}
	time.Sleep(esperaOPN)
	falha := testarSaida()
	if falha == nil {
		if d, _, _, e := coletarPFSense(a); e == nil {
			for _, l := range d.Links {
				if l.ID == alvo && !l.Uso {
					falha = errors.New("o pfSense continuou no link anterior")
				}
			}
		}
	} else {
		falha = fmt.Errorf("sem internet pelo outro link: %w", falha)
	}
	if falha == nil {
		return nil
	}
	if e := trocar(antes); e != nil {
		return fmt.Errorf("%w. E não consegui voltar: %v", falha, e)
	}
	return fmt.Errorf("%w. Voltei ao anterior", falha)
}
