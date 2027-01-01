package main

import (
	"os"
	"testing"
)

func TestWindowsUpdateReal(t *testing.T) {
	if os.Getenv("SJ_WINDOWS_REAL") != "1" {
		t.Skip("só no CI")
	}
	// Só procura: instalar levaria horas e poderia reiniciar a máquina do teste.
	l, falta, err := rodarWU("todas", true, func(f, n int) {})
	t.Logf("encontradas=%d falta=%v erro=%v %+v", len(l), falta, err, l)
	if err != nil {
		t.Errorf("busca: %v", err)
	}
	if err := reiniciarWU(false); err != nil {
		t.Fatal(err)
	}
	if err := reiniciarWU(true); err != nil {
		t.Fatal(err)
	}
}
