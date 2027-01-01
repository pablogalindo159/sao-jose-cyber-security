package main

import (
	"fmt"
	"path/filepath"
	"testing"
	"time"
)

func ev41(codigo int, botao string) string {
	return fmt.Sprintf(`<Event xmlns='http://schemas.microsoft.com/win/2004/08/events/event'><System><Provider Name='Microsoft-Windows-Kernel-Power' Guid='{331c3b3a-2005-44c2-ac5e-77220c37d6b4}'/><EventID>41</EventID><TimeCreated SystemTime='2026-12-31T17:40:01.1Z'/></System><EventData><Data Name='BugcheckCode'>%d</Data><Data Name='BugcheckParameter1'>0x3</Data><Data Name='PowerButtonTimestamp'>%s</Data></EventData></Event>`, codigo, botao)
}

func ev6008(t time.Time) string {
	b := ""
	for _, n := range []int{t.Year(), int(t.Month()), int(t.Weekday()), t.Day(), t.Hour(), t.Minute(), t.Second(), 0} {
		b += fmt.Sprintf("%02X%02X", n&255, n>>8)
	}
	return `<Event xmlns='http://schemas.microsoft.com/win/2004/08/events/event'><System><Provider Name='EventLog'/><EventID Qualifiers='32768'>6008</EventID></System><EventData><Data>14:32:05</Data><Data>31/12/2026</Data><Binary>` + b + b + `</Binary></EventData></Event>`
}

func TestQuedasDoComputador(t *testing.T) {
	ligou := time.Date(2026, 12, 31, 14, 40, 0, 0, time.Local)
	caiu := time.Date(2026, 12, 31, 14, 32, 5, 0, time.Local)
	if montarQueda(nil, ligou) != nil {
		t.Fatal("inventou queda")
	}
	if q := montarQueda([]string{ev41(0, "0"), ev6008(caiu)}, ligou); q.Codigo != "" || q.Botao || q.Em != caiu.Unix() || q.Aprox {
		t.Fatalf("energia: %+v", q)
	}
	if q := montarQueda([]string{ev41(0, "132537")}, ligou); !q.Botao || !q.Aprox || q.Em != ligou.Unix() {
		t.Fatalf("botão: %+v", q)
	}
	if q := montarQueda([]string{ev41(159, "0"), ev6008(caiu)}, ligou); q.Codigo != "0x0000009F" {
		t.Fatalf("tela azul: %+v", q)
	}
	wer := `<Event xmlns='http://schemas.microsoft.com/win/2004/08/events/event'><System><EventID>1001</EventID></System><EventData><Data Name='param1'>0x0000000a (0x1, 0x2)</Data><Data Name='param2'>C:\Windows\MEMORY.DMP</Data></EventData></Event>`
	if q := montarQueda([]string{ev41(0, "0"), wer, "lixo"}, ligou); q.Codigo != "0x0000000A" {
		t.Fatalf("relatório: %+v", q)
	}

	arq := filepath.Join(t.TempDir(), "partida.json")
	inicio, lidas := time.Now().Add(-time.Minute), 0
	novo := func() *vigiaQuedas {
		return &vigiaQuedas{arquivo: arq, ligou: func() time.Time { return inicio }, ler: func(time.Time) ([]string, bool) { lidas++; return []string{ev41(0, "0")}, true }}
	}
	v := novo()
	if v.conferir() != nil || lidas != 0 {
		t.Fatal("conferiu cedo demais")
	}
	inicio = time.Now().Add(-10 * time.Minute)
	if v.conferir() == nil || v.conferir() == nil || lidas != 1 {
		t.Fatal("deveria repetir até o painel receber, sem ler de novo")
	}
	v.entregue()
	if v.conferir() != nil || novo().conferir() != nil || lidas != 1 {
		t.Fatal("repetiu na mesma partida")
	}
	inicio = time.Now().Add(-6 * time.Minute)
	if novo().conferir() == nil {
		t.Fatal("não viu a partida nova")
	}
}
