package main

import (
	"bytes"
	"encoding/base64"
	"fmt"
	"image"
	"image/color"
	"image/png"
	"maps"
	"os"
	"slices"
	"testing"
	"unsafe"
)

// fotografarJanela guarda a imagem para conferência visual no GitHub.
func fotografarJanela(t *testing.T) {
	if os.Getenv("SJ_FOTO") == "" {
		return
	}
	var r ret
	_, _, _ = user32.NewProc("GetWindowRect").Call(infoAberta, uintptr(unsafe.Pointer(&r)))
	l, a := r.d-r.e, r.b-r.t
	cab := struct {
		tam          uint32
		larg, alt    int32
		planos, bits uint16
		resto        [6]uint32
	}{tam: 40, larg: l, alt: -a, planos: 1, bits: 32}
	var p unsafe.Pointer
	h, _, _ := pCriaImagem.Call(0, uintptr(unsafe.Pointer(&cab)), 0, uintptr(unsafe.Pointer(&p)), 0, 0)
	tela, _, _ := gdi32.NewProc("CreateCompatibleDC").Call(0)
	_, _, _ = pUsaObjeto.Call(tela, h)
	_, _, _ = user32.NewProc("PrintWindow").Call(infoAberta, tela, 2)
	b := unsafe.Slice((*byte)(p), int(l*a*4))
	conta := map[color.RGBA]int{}
	px := func(i int) color.RGBA { return color.RGBA{b[i+2] & 0xF0, b[i+1] & 0xF0, b[i] & 0xF0, 255} }
	for i := 0; i < len(b); i += 4 {
		conta[px(i)]++
	}
	cores := slices.SortedFunc(maps.Keys(conta), func(x, y color.RGBA) int { return conta[y] - conta[x] })
	pal := color.Palette{}
	for _, c := range cores[:min(len(cores), 32)] {
		pal = append(pal, c)
	}
	m := image.NewPaletted(image.Rect(0, 0, int(l), int(a)), pal)
	for i := 0; i < len(b); i += 4 {
		m.Pix[i/4] = uint8(pal.Index(px(i)))
	}
	var s bytes.Buffer
	_ = (&png.Encoder{CompressionLevel: png.BestCompression}).Encode(&s, m)
	// O GitHub corta cada aviso em 4096 letras.
	x := base64.StdEncoding.EncodeToString(s.Bytes())
	for n := 0; len(x) > 0; n++ {
		k := min(len(x), 3900)
		fmt.Printf("\n::notice::FOTO%02d%s\n", n, x[:k])
		x = x[k:]
	}
}
