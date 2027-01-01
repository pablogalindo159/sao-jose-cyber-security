package main

import (
	"os"
	"testing"
	"time"
)

func TestNobreakWindows(t *testing.T) {
	n := energiaNobreak(energiaWin{Tomada: 0, Sinais: 4, Pct: 12, Segundos: 300})
	if n == nil || !n.Bateria || !n.Fraca || *n.Pct != 12 || *n.Minutos != 5 {
		t.Fatalf("%+v", n)
	}
	if n := energiaNobreak(energiaWin{Tomada: 1, Sinais: 8, Pct: 90, Segundos: 0xFFFFFFFF}); n.Bateria || n.Minutos != nil {
		t.Fatalf("%+v", n)
	}
	if energiaNobreak(energiaWin{Tomada: 1, Sinais: 128, Pct: 255}) != nil {
		t.Fatal("sem bateria não é nobreak")
	}
	if os.Getenv("SJ_WINDOWS_REAL") == "" {
		t.Skip()
	}
	if _, err := nobreakUSB(); err != nil {
		t.Fatal(err)
	}
	// Marca o desligamento de verdade e cancela em seguida.
	if err := desligarEnergia(""); err != nil {
		t.Fatal(err)
	}
	time.Sleep(time.Second)
	if err := cancelarDesligar(); err != nil {
		t.Fatal(err)
	}
}
