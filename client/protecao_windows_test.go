package main

import (
	"os"
	"os/exec"
	"testing"
)

// Pede o desligamento de verdade com folga e cancela em seguida.
func TestComandoDeDesligar(t *testing.T) {
	if os.Getenv("SJ_WINDOWS_REAL") == "" {
		t.Skip("só no Windows de teste")
	}
	antes := segundosDesligar
	segundosDesligar = 300
	defer func() { segundosDesligar = antes }()
	err := desligarMaquina("teste")
	if b, e := exec.Command(sistema32("shutdown.exe"), "/a").CombinedOutput(); err == nil && e != nil {
		t.Fatalf("não cancelou: %s", b)
	}
	if err != nil {
		t.Fatal(err)
	}
}
