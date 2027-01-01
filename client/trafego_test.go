package main

import (
	"os"
	"testing"
	"time"
)

func TestMedidorDeRede(t *testing.T) {
	var m medidorRede
	t0 := time.Now()
	if m.medir(map[string]contagem{"a": {1000, 500}}, t0) != nil {
		t.Error("a primeira leitura não tem com o que comparar")
	}
	if m.medir(map[string]contagem{"a": {9000, 500}}, t0.Add(time.Second)) != nil {
		t.Error("intervalo curto distorce")
	}
	// 7,5 MB em 60 s dão 1 Mbps; placa nova não entra na conta.
	r := m.medir(map[string]contagem{"a": {1000 + 7_500_000, 500 + 750_000}, "b": {1 << 40, 1 << 40}}, t0.Add(time.Minute))
	if r == nil || r.Rx != 1e6 || r.Tx != 1e5 {
		t.Fatalf("%+v", r)
	}
	if r = m.medir(map[string]contagem{"a": {10, 10}, "b": {1 << 40, 1 << 40}}, t0.Add(2*time.Minute)); r == nil || r.Rx != 0 {
		t.Errorf("contador zerado: %+v", r)
	}
	if m.medir(map[string]contagem{}, t0.Add(3*time.Minute)) != nil {
		t.Error("sem placa não há medida")
	}
}

func TestContadoresReais(t *testing.T) {
	if os.Getenv("SJ_WINDOWS_REAL") == "" {
		t.Skip("só no GitHub")
	}
	c := contadoresRede()
	t.Logf("%+v", c)
	tem := false
	for _, x := range c {
		tem = tem || x.rx > 1<<20
	}
	if !tem {
		t.Error("deveria achar a placa com o que já foi baixado nesta máquina")
	}
}
