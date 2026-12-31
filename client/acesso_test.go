package main

import (
	"os"
	"path/filepath"
	"testing"
)

func TestEscolherRemoto(t *testing.T) {
	d := t.TempDir()
	comum := filepath.Join(d, "RustDesk", "rustdesk.exe")
	if g := escolherRemoto(d); g != comum {
		t.Fatalf("sem a nossa marca devia usar o comum: %s", g)
	}
	nosso := filepath.Join(d, "InfoSaoJoseRemoto", "InfoSaoJoseRemoto.exe")
	if err := os.MkdirAll(filepath.Dir(nosso), 0o755); err != nil {
		t.Fatal(err)
	}
	if err := os.WriteFile(nosso, nil, 0o644); err != nil {
		t.Fatal(err)
	}
	if g := escolherRemoto(d); g != nosso {
		t.Fatalf("devia preferir o nosso: %s", g)
	}
}

func TestRespostaSenha(t *testing.T) {
	for r, ok := range map[string]bool{"Done!": true, "": true, "Settings are disabled!": false, "Changing permanent password is disabled!": false} {
		if (respostaSenha(r) == nil) != ok {
			t.Errorf("%q", r)
		}
	}
}
