package main

import (
	"bytes"
	"encoding/base64"
	"fmt"
	"image"
	"image/png"
	"os"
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
	m := image.NewNRGBA(image.Rect(0, 0, int(l), int(a)))
	for i := 0; i < len(b); i += 4 {
		m.Pix[i], m.Pix[i+1], m.Pix[i+2], m.Pix[i+3] = b[i+2]&0xF8, b[i+1]&0xF8, b[i]&0xF8, 255
	}
	var s bytes.Buffer
	_ = (&png.Encoder{CompressionLevel: png.BestCompression}).Encode(&s, m)
	fmt.Printf("\n::notice::FOTO%s\n", base64.StdEncoding.EncodeToString(s.Bytes()))
}
