package main

import (
	"os"
	"runtime"
	"testing"
	"time"
	"unsafe"
)

// Cria a janela de verdade, copia os dados e fecha com o teclado.
func TestJanelaDeInformacoes(t *testing.T) {
	if os.Getenv("SJ_WINDOWS_REAL") == "" {
		t.Skip("só no Windows de teste")
	}
	runtime.LockOSThread()
	nitidez()
	l := dadosDoComputador()
	if len(l) < 6 || l[0].valor == "" {
		t.Fatalf("%+v", l)
	}
	t.Logf("%+v", l)
	// Abrir duas vezes não pode acumular janela.
	for range 2 {
		if err := mostrarInfo(l); err != nil {
			t.Fatal(err)
		}
	}
	peek := user32.NewProc("PeekMessageW")
	bombear := func(d time.Duration) {
		for fim := time.Now().Add(d); time.Now().Before(fim); time.Sleep(10 * time.Millisecond) {
			var m mensagem
			for {
				if r, _, _ := peek.Call(uintptr(unsafe.Pointer(&m)), 0, 0, 0, 1); r == 0 {
					break
				}
				if !ehDaInfo(&m) {
					_, _, _ = pTranslate.Call(uintptr(unsafe.Pointer(&m)))
					_, _, _ = pDispatch.Call(uintptr(unsafe.Pointer(&m)))
				}
			}
		}
	}
	bombear(500 * time.Millisecond)
	fotografarJanela(t)
	if err := copiarTexto(infoTexto); err != nil {
		t.Errorf("copiar: %v", err)
	}
	_, _, _ = pPostMessage.Call(infoAberta, 0x100, 0x1B, 0)
	bombear(500 * time.Millisecond)
	if infoAberta != 0 {
		t.Error("Esc deveria fechar")
	}
}
