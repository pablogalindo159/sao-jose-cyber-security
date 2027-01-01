package main

import (
	"fmt"
	"net/url"
	"strings"
)

// O que a janela "Informações deste computador" mostra. Nenhuma senha.
type linhaInfo struct{ nome, valor string }

const telefoneSuporte = "(41) 3283-0558"

func tamanhoGB(b uint64) string {
	g := float64(b) / (1 << 30)
	if g >= 1024 {
		return strings.Replace(fmt.Sprintf("%.1f TB", g/1024), ".", ",", 1)
	}
	return fmt.Sprintf("%.0f GB", g)
}

// 123456789 vira 123 456 789, mais fácil de ditar por telefone.
func separarID(s string) string {
	for _, c := range s {
		if c < '0' || c > '9' {
			return s
		}
	}
	r := ""
	for i, c := range s {
		if i > 0 && (len(s)-i)%3 == 0 {
			r += " "
		}
		r += string(c)
	}
	return r
}

func textoInfo(l []linhaInfo) string {
	var b strings.Builder
	for _, x := range l {
		fmt.Fprintf(&b, "%s: %s\r\n", x.nome, x.valor)
	}
	return strings.TrimRight(b.String(), "\r\n")
}

func linkWhatsApp(texto string) string {
	const base = "https://wa.me/554132830558"
	if texto == "" {
		return base
	}
	t := "Olá, preciso de suporte neste computador.\n\n" + strings.ReplaceAll(texto, "\r\n", "\n")
	return base + "?text=" + strings.ReplaceAll(url.QueryEscape(t), "+", "%20")
}
