package main

import (
	"net/url"
	"strings"
	"testing"
)

func TestTextosDaInfo(t *testing.T) {
	for a, b := range map[string]string{"123456789": "123 456 789", "1234567890": "1 234 567 890", "loja-01": "loja-01", "": ""} {
		if g := separarID(a); g != b {
			t.Errorf("%q: %q", a, g)
		}
	}
	if a, b := tamanhoGB(237<<30), tamanhoGB(1843<<30); a != "237 GB" || b != "1,8 TB" {
		t.Error(a, b)
	}
	s := textoInfo([]linhaInfo{{"Usuário", "joão & cia"}, {"IP", "10.0.0.2"}})
	if s != "Usuário: joão & cia\r\nIP: 10.0.0.2" {
		t.Errorf("%q", s)
	}
	l := linkWhatsApp(s)
	u, err := url.Parse(l)
	if err != nil || u.Host != "wa.me" || len(u.Query()) != 1 || !strings.HasSuffix(u.Query().Get("text"), "Usuário: joão & cia\nIP: 10.0.0.2") {
		t.Error(l, err)
	}
	if linkWhatsApp("") != "https://wa.me/554132830558" {
		t.Error("link simples")
	}
}
