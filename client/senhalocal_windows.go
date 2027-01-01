package main

import (
	"context"
	"encoding/json"
	"errors"
	"os"
	"time"
	"unsafe"

	"golang.org/x/sys/windows"
)

var canalSenha = `\\.\pipe\SJCyberSuporte`

func dpapi(b []byte, f func(a, r *windows.DataBlob) error) ([]byte, error) {
	if len(b) == 0 {
		return nil, errors.New("vazio")
	}
	a, r := windows.DataBlob{Size: uint32(len(b)), Data: &b[0]}, windows.DataBlob{}
	if err := f(&a, &r); err != nil {
		return nil, err
	}
	defer func() { _, _ = windows.LocalFree(windows.Handle(unsafe.Pointer(r.Data))) }()
	return append([]byte{}, unsafe.Slice(r.Data, r.Size)...), nil
}

func cifrarLocal(b []byte) ([]byte, error) {
	return dpapi(b, func(a, r *windows.DataBlob) error { return windows.CryptProtectData(a, nil, nil, 0, nil, 1, r) })
}

func decifrarLocal(b []byte) ([]byte, error) {
	return dpapi(b, func(a, r *windows.DataBlob) error { return windows.CryptUnprotectData(a, nil, nil, 0, nil, 1, r) })
}

// Só quem está usando este computador consegue pedir; pela rede, não.
func servirSenhaLocal(ctx context.Context, gerar func() respostaSenhaLocal) {
	sd, err := windows.SecurityDescriptorFromString("D:P(D;;GA;;;NU)(A;;GA;;;SY)(A;;GA;;;BA)(A;;GR;;;IU)")
	if err != nil {
		registrar("Senha temporária: %v", err)
		return
	}
	sa := windows.SecurityAttributes{SecurityDescriptor: sd}
	sa.Length = uint32(unsafe.Sizeof(sa))
	n, _ := windows.UTF16PtrFromString(canalSenha)
	h, err := windows.CreateNamedPipe(n, 2|windows.FILE_FLAG_FIRST_PIPE_INSTANCE, windows.PIPE_REJECT_REMOTE_CLIENTS, 1, 1024, 1024, 0, &sa)
	if err != nil {
		registrar("Senha temporária: canal não abriu: %v", err)
		return
	}
	defer func() { _ = windows.CloseHandle(h) }()
	go func() {
		<-ctx.Done()
		// Destrava a espera abaixo.
		_, _ = pedirCanal()
	}()
	for ctx.Err() == nil {
		if err := windows.ConnectNamedPipe(h, nil); err != nil && !errors.Is(err, windows.ERROR_PIPE_CONNECTED) {
			if !espera(ctx, time.Second) {
				return
			}
			_ = windows.DisconnectNamedPipe(h)
			continue
		}
		if ctx.Err() == nil {
			b, _ := json.Marshal(gerar())
			var e uint32
			_ = windows.WriteFile(h, b, &e, nil)
			// Quem conecta e não lê não pode prender o canal.
			lido := make(chan struct{})
			go func() { _ = windows.FlushFileBuffers(h); close(lido) }()
			select {
			case <-lido:
			case <-time.After(5 * time.Second):
			}
		}
		_ = windows.DisconnectNamedPipe(h)
	}
}

func pedirCanal() ([]byte, error) {
	n, _ := windows.UTF16PtrFromString(canalSenha)
	// O serviço só pode saber quem é, não agir em nome de quem pediu.
	const soIdentificar = 0x00100000 | 0x00010000
	h, err := windows.CreateFile(n, windows.GENERIC_READ, 0, nil, windows.OPEN_EXISTING, soIdentificar, 0)
	if err != nil {
		return nil, err
	}
	f := os.NewFile(uintptr(h), "canal")
	defer f.Close()
	b := make([]byte, 1024)
	k, err := f.Read(b)
	return b[:k], err
}

func pedirSenhaLocal() respostaSenhaLocal {
	var r respostaSenhaLocal
	b, err := pedirCanal()
	if errors.Is(err, windows.ERROR_PIPE_BUSY) {
		return respostaSenhaLocal{Erro: "Aguarde um instante e tente de novo."}
	}
	if err != nil || json.Unmarshal(b, &r) != nil {
		return respostaSenhaLocal{Erro: "Não foi possível gerar. Ligue para o suporte."}
	}
	return r
}
