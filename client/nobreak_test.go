package main

import (
	"errors"
	"net"
	"os"
	"path/filepath"
	"testing"
	"time"

	"github.com/gosnmp/gosnmp"
)

func ip(n int) *int { return &n }

func vigiaTeste(t *testing.T) (*vigiaNobreak, *Nobreak, *error, *time.Time, *[]string) {
	n, erro, hora, feito := &Nobreak{Pct: ip(100)}, new(error), new(time.Time), &[]string{}
	*hora = time.Unix(1e9, 0)
	v := &vigiaNobreak{arquivo: filepath.Join(t.TempDir(), "d", "energia.json"), agora: func() time.Time { return *hora },
		lerUSB: func() (*Nobreak, error) {
			if *erro != nil {
				return nil, *erro
			}
			x := *n
			return &x, nil
		},
		desligar: func(string) error { *feito = append(*feito, "desligar"); return nil },
		cancelar: func() error { *feito = append(*feito, "cancelar"); return nil }}
	return v, n, erro, hora, feito
}

func TestNobreakDesligaECancela(t *testing.T) {
	v, n, _, hora, feito := vigiaTeste(t)
	v.ajustar(&ConfNobreak{Pct: 30})
	passo := func() { *hora = hora.Add(15 * time.Second); v.conferir() }
	n.Pct = ip(10) // bateria baixa com energia: está recarregando
	passo()
	passo()
	n.Bateria, n.Pct = true, ip(80)
	passo()
	passo()
	n.Pct = ip(5)
	passo()
	n.Pct = ip(79) // leitura errada isolada
	passo()
	if len(*feito) != 0 {
		t.Fatal(*feito)
	}
	n.Pct = ip(30)
	passo()
	passo()
	passo()
	if len(*feito) != 1 || (*feito)[0] != "desligar" {
		t.Fatal(*feito)
	}
	if _, err := os.Stat(v.arquivo); err != nil {
		t.Fatal("o aviso precisa sobreviver ao desligamento")
	}
	n.Bateria = false
	passo()
	passo()
	if len(*feito) != 2 || (*feito)[1] != "cancelar" {
		t.Fatal(*feito)
	}
	e := v.tirarEventos()
	if len(e) != 2 || e[0].Tipo != "energia_desligou" || e[1].Tipo != "energia_cancelou" {
		t.Fatalf("%+v", e)
	}
	if _, err := os.Stat(v.arquivo); err == nil {
		t.Fatal("aviso velho ficou guardado")
	}
}

func TestNobreakPorTempoEComunicacaoPerdida(t *testing.T) {
	v, n, erro, hora, feito := vigiaTeste(t)
	v.ajustar(&ConfNobreak{Minutos: 5})
	// Nunca leu nada: não pode desligar.
	*erro = errors.New("sem resposta")
	for range 100 {
		*hora = hora.Add(time.Minute)
		v.conferir()
	}
	if len(*feito) != 0 {
		t.Fatal("desligou sem saber se faltou energia")
	}
	*erro = nil
	n.Bateria = true
	v.conferir()
	// O switch apagou com a energia já em falta: o tempo continua.
	*erro = errors.New("sem resposta")
	for range 3 {
		*hora = hora.Add(2 * time.Minute)
		v.conferir()
	}
	if len(*feito) != 0 {
		t.Fatal(*feito)
	}
	*hora = hora.Add(15 * time.Second)
	v.conferir()
	if len(*feito) != 1 {
		t.Fatal(*feito)
	}
	// Regra desligada no painel com o desligamento já marcado: cancela.
	v.ajustar(nil)
	v.conferir()
	if len(*feito) != 2 {
		t.Fatal(*feito)
	}
}

func TestNobreakNUT(t *testing.T) {
	n := lerNUT("battery.charge: 42\nbattery.runtime: 600\nups.load: 17\nups.status: OB DISCHRG LB RB\n")
	if n == nil || !n.Bateria || !n.Fraca || !n.Trocar || *n.Pct != 42 || *n.Minutos != 10 || *n.Carga != 17 {
		t.Fatalf("%+v", n)
	}
	if n := lerNUT("ups.status: OL CHRG\n"); n.Bateria || n.Pct != nil {
		t.Fatalf("%+v", n)
	}
	if lerNUT("Error: Driver not connected") != nil {
		t.Fatal("erro não é leitura")
	}
}

// Nobreak de mentira que fala SNMP de verdade, pela rede.
func nobreakFalso(t *testing.T, l map[string]int) Alvo {
	c, err := net.ListenPacket("udp", "127.0.0.1:0")
	if err != nil {
		t.Fatal(err)
	}
	t.Cleanup(func() { c.Close() })
	go func() {
		b := make([]byte, 4096)
		for {
			n, de, err := c.ReadFrom(b)
			if err != nil {
				return
			}
			p, err := gosnmp.Default.SnmpDecodePacket(b[:n])
			if err != nil || p.Community != "sj" {
				continue
			}
			r := &gosnmp.SnmpPacket{Version: gosnmp.Version2c, Community: p.Community, PDUType: gosnmp.GetResponse, RequestID: p.RequestID}
			for _, v := range p.Variables {
				x := gosnmp.SnmpPDU{Name: v.Name, Type: gosnmp.NoSuchObject}
				if n, ok := l[v.Name]; ok {
					x.Type, x.Value = gosnmp.Integer, n
					if v.Name == apcTempo {
						x.Type, x.Value = gosnmp.TimeTicks, uint32(n)
					}
				}
				r.Variables = append(r.Variables, x)
			}
			if o, err := r.MarshalMsg(); err == nil {
				_, _ = c.WriteTo(o, de)
			}
		}
	}()
	return Alvo{IP: "127.0.0.1", IntPorta: c.LocalAddr().(*net.UDPAddr).Port, Senha: "sj"}
}

func TestNobreakSNMP(t *testing.T) {
	n, err := lerNobreakRede(nobreakFalso(t, map[string]int{upsBateria: 3, upsMinutos: 7, upsPct: 21, upsSaida: 5, upsCarga: 33}))
	if err != nil || !n.Bateria || !n.Fraca || *n.Pct != 21 || *n.Minutos != 7 || *n.Carga != 33 {
		t.Fatalf("%+v %v", n, err)
	}
	n, err = lerNobreakRede(nobreakFalso(t, map[string]int{apcBateria: 2, apcPct: 100, apcTempo: 180000, apcTrocar: 2, apcSaida: 2, apcCarga: 12}))
	if err != nil || n.Bateria || n.Fraca || !n.Trocar || *n.Minutos != 30 {
		t.Fatalf("%+v %v", n, err)
	}
	if n, err = lerNobreakRede(nobreakFalso(t, nil)); n != nil || err == nil {
		t.Fatal("equipamento comum não é nobreak")
	}
}
