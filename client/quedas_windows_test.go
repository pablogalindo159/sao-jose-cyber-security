package main

import (
	"os"
	"os/exec"
	"strings"
	"testing"
	"time"
)

func TestQuedaNoWindowsReal(t *testing.T) {
	if os.Getenv("SJ_WINDOWS_REAL") != "1" {
		t.Skip("só no CI")
	}
	agora := time.Now()
	if l, ok := lerQuedas(agora.Add(-time.Minute)); !ok || len(l) != 0 {
		t.Fatalf("leitura limpa: %v %v", ok, l)
	}
	// Grava um 6008 de mentira, no mesmo formato do Windows.
	caiu := agora.Add(-8 * time.Minute).Truncate(time.Second)
	h, _, _ := strings.Cut(strings.SplitN(ev6008(caiu), "<Binary>", 2)[1], "<")
	b, err := exec.Command("powershell", "-NoProfile", "-Command", "$h='"+h+"'; $b=[byte[]]@(for($i=0;$i -lt $h.Length;$i+=2){[Convert]::ToByte($h.Substring($i,2),16)}); Write-EventLog -LogName System -Source EventLog -EventId 6008 -EntryType Error -Message teste -RawData $b").CombinedOutput()
	if err != nil {
		t.Skipf("o Windows não deixou gravar o registro de teste: %s", b)
	}
	l, ok := lerQuedas(agora.Add(-time.Minute))
	if !ok || len(l) == 0 {
		t.Fatalf("não leu: %v %v", ok, l)
	}
	if q := montarQueda(l, agora.Add(-5*time.Minute)); q == nil || q.Em != caiu.Unix() {
		t.Fatalf("%+v, esperado %d\n%s", q, caiu.Unix(), l[0])
	}
}
