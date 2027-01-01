package main

import (
	"encoding/hex"
	"encoding/json"
	"encoding/xml"
	"fmt"
	"os"
	"path/filepath"
	"strconv"
	"strings"
	"time"
)

// O computador desligou sem ser pelo Windows: energia, travamento, botão ou tela azul.
type Queda struct {
	Codigo string `json:"codigo,omitempty"` // da tela azul, como 0x0000009F
	Botao  bool   `json:"botao"`            // botão de ligar segurado
	Em     int64  `json:"em"`
	Aprox  bool   `json:"aprox"` // só se sabe quando ele voltou
}

type eventoXML struct {
	Sistema struct {
		ID   int `xml:"EventID"`
		Hora struct {
			Em string `xml:"SystemTime,attr"`
		} `xml:"TimeCreated"`
	} `xml:"System"`
	Dados struct {
		Data []struct {
			Nome  string `xml:"Name,attr"`
			Valor string `xml:",chardata"`
		} `xml:"Data"`
		Binario string `xml:"Binary"`
	} `xml:"EventData"`
}

// Junta os registros 41, 6008 e 1001 da mesma partida do Windows em uma queda só.
func montarQueda(l []string, ligou time.Time) *Queda {
	var q *Queda
	quando := time.Time{}
	for _, x := range l {
		var e eventoXML
		if xml.Unmarshal([]byte(x), &e) != nil {
			continue
		}
		d := map[string]string{}
		for _, v := range e.Dados.Data {
			d[v.Nome] = strings.TrimSpace(v.Valor)
		}
		if q == nil {
			q = &Queda{}
		}
		switch e.Sistema.ID {
		case 41:
			if n, err := strconv.ParseUint(d["BugcheckCode"], 0, 64); err == nil && n != 0 && q.Codigo == "" {
				q.Codigo = fmt.Sprintf("0x%08X", n)
			}
			q.Botao = q.Botao || d["PowerButtonTimestamp"] != "" && d["PowerButtonTimestamp"] != "0" || strings.EqualFold(d["LongPowerButtonPressDetected"], "true")
		case 1001:
			c, _, _ := strings.Cut(d["param1"], " ")
			if n, err := strconv.ParseUint(c, 0, 64); err == nil && n != 0 {
				q.Codigo = fmt.Sprintf("0x%08X", n)
			}
		case 6008:
			if t, ok := horaSistema(e.Dados.Binario); ok && t.Before(ligou.Add(time.Minute)) && t.After(quando) {
				quando = t
			}
		}
	}
	if q == nil {
		return nil
	}
	q.Em, q.Aprox = quando.Unix(), false
	if quando.IsZero() {
		q.Em, q.Aprox = ligou.Unix(), true
	}
	if q.Codigo != "" {
		q.Botao = false
	}
	return q
}

// O 6008 traz a hora em texto, que muda com o idioma; o anexo binário tem a mesma hora em SYSTEMTIME local.
func horaSistema(h string) (time.Time, bool) {
	b, err := hex.DecodeString(strings.TrimSpace(h))
	if err != nil || len(b) < 16 {
		return time.Time{}, false
	}
	n := func(i int) int { return int(b[i*2]) | int(b[i*2+1])<<8 }
	if n(0) < 2000 || n(0) > 2100 || n(1) < 1 || n(1) > 12 || n(3) < 1 || n(3) > 31 || n(4) > 23 || n(5) > 59 || n(6) > 59 {
		return time.Time{}, false
	}
	return time.Date(n(0), time.Month(n(1)), n(3), n(4), n(5), n(6), 0, time.Local), true
}

// Confere uma vez a cada partida, cinco minutos depois de ligar: antes disso o Windows pode não ter anotado a tela azul.
type vigiaQuedas struct {
	arquivo string
	ler     func(ligou time.Time) ([]string, bool)
	ligou   func() time.Time
	pronta  bool
	queda   *Queda
}

func novoVigiaQuedas(exe string) *vigiaQuedas {
	return &vigiaQuedas{arquivo: filepath.Join(filepath.Dir(exe), "partida.json"), ler: lerQuedas,
		ligou: func() time.Time { return time.Now().Add(-time.Duration(ligadaHa()) * time.Second) }}
}

func (v *vigiaQuedas) conferir() *Queda {
	if v.pronta {
		return v.queda
	}
	l := v.ligou()
	if time.Since(l) < 5*time.Minute {
		return nil
	}
	var visto int64
	if b, err := os.ReadFile(v.arquivo); err == nil {
		_ = json.Unmarshal(b, &visto)
	}
	// Mesma partida de antes, com folga para o acerto do relógio.
	if d := l.Unix() - visto; d > -120 && d < 120 {
		v.pronta = true
		return nil
	}
	reg, ok := v.ler(l)
	if !ok {
		return nil
	}
	v.pronta, v.queda = true, montarQueda(reg, l)
	if v.queda == nil {
		v.entregue()
	} else {
		registrar("O computador tinha desligado sem aviso: %+v", *v.queda)
	}
	return v.queda
}

// O painel recebeu: não repete nesta partida.
func (v *vigiaQuedas) entregue() {
	if !v.pronta {
		return
	}
	v.queda = nil
	b, _ := json.Marshal(v.ligou().Unix())
	_ = os.WriteFile(v.arquivo, b, 0o600)
}
