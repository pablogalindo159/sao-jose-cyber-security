package main

import (
	"bytes"
	"context"
	"os"
	"runtime"
	"strings"
	"testing"
	"time"
	"unsafe"

	"golang.org/x/sys/windows"
	"golang.org/x/sys/windows/registry"
)

// Cria a janela de verdade, copia os dados e fecha com o teclado.
func TestJanelaDeInformacoes(t *testing.T) {
	if os.Getenv("SJ_WINDOWS_REAL") == "" {
		t.Skip("só no Windows de teste")
	}
	runtime.LockOSThread()
	nitidez()
	l, _ := dadosDoComputador()
	if len(l) < 6 || l[0].valor == "" {
		t.Fatalf("%+v", l)
	}
	t.Logf("%+v", l)
	// Abrir duas vezes não pode acumular janela.
	for range 2 {
		if err := mostrarInfo(l, true); err != nil {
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
	// Serviço de mentira, canal de verdade.
	ctx, para := context.WithCancel(context.Background())
	defer para()
	n := 0
	go servirSenhaLocal(ctx, func() respostaSenhaLocal {
		n++
		return respostaSenhaLocal{Senha: "k7m29xpw", Ate: time.Now().Add(4 * time.Second)}
	})
	bombear(500 * time.Millisecond)
	texto := func(h uintptr) string {
		b := make([]uint16, 64)
		_, _, _ = pEnviaMsg.Call(h, 0xD, 64, uintptr(unsafe.Pointer(&b[0])))
		return windows.UTF16ToString(b)
	}
	_, _, _ = pPostMessage.Call(infoAberta, 0x111, botaoSenha, 0)
	bombear(2 * time.Second)
	if x := texto(infoSenha); n != 1 || !strings.HasPrefix(x, "k7m2 9xpw   até ") {
		t.Errorf("senha na tela: %q, pedidos %d", x, n)
	}
	if strings.Contains(infoTexto, "k7m2") {
		t.Error("a senha não pode ir para a cópia nem para o WhatsApp")
	}
	fotografarJanela(t)
	bombear(4 * time.Second)
	if x := texto(infoSenha); x != "Vencida" {
		t.Errorf("depois de vencer: %q", x)
	}
	if err := copiarTexto(infoTexto); err != nil {
		t.Errorf("copiar: %v", err)
	}
	_, _, _ = pPostMessage.Call(infoAberta, 0x100, 0x1B, 0)
	bombear(500 * time.Millisecond)
	if infoAberta != 0 {
		t.Error("Esc deveria fechar")
	}
}

func TestCofreLocal(t *testing.T) {
	c, err := cifrarLocal([]byte("segredo"))
	if err != nil || bytes.Contains(c, []byte("segredo")) {
		t.Fatal(err)
	}
	if b, err := decifrarLocal(c); err != nil || string(b) != "segredo" {
		t.Fatal(string(b), err)
	}
}

func TestFixarIcone(t *testing.T) {
	antes := chaveIcones
	chaveIcones = `Software\SJCyberTeste`
	t.Cleanup(func() {
		for _, n := range []string{"1", "2", "3"} {
			_ = registry.DeleteKey(registry.CURRENT_USER, chaveIcones+`\`+n)
		}
		_ = registry.DeleteKey(registry.CURRENT_USER, chaveIcones)
		chaveIcones = antes
	})
	if promoverIcone() {
		t.Error("sem a lista do Windows 11 não há o que fazer")
	}
	for n, c := range map[string]string{"1": `{6D809377-6AF0-444B-8957-A3773F02200E}\Sao Jose Cyber Security\sjcyber-bandeja.exe`, "2": `C:\Outro\programa.exe`} {
		k, _, err := registry.CreateKey(registry.CURRENT_USER, chaveIcones+`\`+n, registry.SET_VALUE)
		if err != nil {
			t.Fatal(err)
		}
		_ = k.SetStringValue("ExecutablePath", c)
		k.Close()
	}
	le := func(n string) int {
		k, err := registry.OpenKey(registry.CURRENT_USER, chaveIcones+`\`+n, registry.QUERY_VALUE)
		if err != nil {
			t.Fatal(err)
		}
		defer k.Close()
		v, _, err := k.GetIntegerValue("IsPromoted")
		if err != nil {
			return -1
		}
		return int(v)
	}
	if !promoverIcone() || le("1") != 1 || le("2") != -1 {
		t.Error("deveria fixar só o nosso", le("1"), le("2"))
	}
}
