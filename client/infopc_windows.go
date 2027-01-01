package main

import (
	"bytes"
	_ "embed"
	"encoding/json"
	"errors"
	"fmt"
	"image"
	"image/png"
	"net"
	"os"
	"strings"
	"time"
	"unsafe"

	"golang.org/x/sys/windows"
)

// Janela "Informações deste computador", aberta pelo ícone perto do relógio.

//go:embed recursos/logo.png
var logoInfo []byte

var (
	gdi32 = windows.NewLazySystemDLL("gdi32.dll")

	pDPIContexto   = user32.NewProc("SetProcessDpiAwarenessContext")
	pDPISistema    = user32.NewProc("GetDpiForSystem")
	pAjustaJanela  = user32.NewProc("AdjustWindowRectEx")
	pParametros    = user32.NewProc("SystemParametersInfoW")
	pDestroi       = user32.NewProc("DestroyWindow")
	pMostra        = user32.NewProc("ShowWindow")
	pEnviaMsg      = user32.NewProc("SendMessageW")
	pTextoJanela   = user32.NewProc("SetWindowTextW")
	pDialogo       = user32.NewProc("IsDialogMessageW")
	pCursor        = user32.NewProc("LoadCursorW")
	pDesenhaTexto  = user32.NewProc("DrawTextW")
	pPreenche      = user32.NewProc("FillRect")
	pFoco          = user32.NewProc("DrawFocusRect")
	pDaFoco        = user32.NewProc("SetFocus")
	pAbreArea      = user32.NewProc("OpenClipboard")
	pLimpaArea     = user32.NewProc("EmptyClipboard")
	pGravaArea     = user32.NewProc("SetClipboardData")
	pFechaArea     = user32.NewProc("CloseClipboard")
	pReserva       = kernel32.NewProc("GlobalAlloc")
	pPrende        = kernel32.NewProc("GlobalLock")
	pSolta         = kernel32.NewProc("GlobalUnlock")
	pLibera        = kernel32.NewProc("GlobalFree")
	pMoveMemoria   = kernel32.NewProc("RtlMoveMemory")
	pFonte         = gdi32.NewProc("CreateFontW")
	pPincel        = gdi32.NewProc("CreateSolidBrush")
	pApagaObjeto   = gdi32.NewProc("DeleteObject")
	pCriaImagem    = gdi32.NewProc("CreateDIBSection")
	pCorTexto      = gdi32.NewProc("SetTextColor")
	pFundoTexto    = gdi32.NewProc("SetBkMode")
	pUsaObjeto     = gdi32.NewProc("SelectObject")
	pCantoRedondo  = gdi32.NewProc("RoundRect")
	pCriaPena      = gdi32.NewProc("CreatePen")
	infoAberta     uintptr
	infoRegistrada bool
	infoTexto      string
	infoYSenha     int32
	infoObjetos    []uintptr
	infoRotulos    map[uintptr]bool
	infoBranco     uintptr
	infoSenha      uintptr // texto ao lado de "Senha temporária"
	infoGerar      uintptr
	infoPedido     int // janela fechada e aberta de novo não recebe resposta antiga
	respostas      = make(chan respostaSenhaLocal, 1)
	pTrava         = user32.NewProc("EnableWindow")
	pParaRelogio   = user32.NewProc("KillTimer")
)

const (
	botaoWhats, botaoCopiar, botaoSenha, botaoFechar = 101, 102, 103, 2 // 2 é o código do Esc
	msgSenha                                         = 0x800A
	larguraInfo                                      = 480
)

type ret struct{ e, t, d, b int32 }

type itemDesenho struct {
	tipo, id, item, acao, estado uint32
	janela, tela                 uintptr
	r                            ret
	dados                        uintptr
}

func nitidez() {
	if pDPIContexto.Find() == nil {
		_, _, _ = pDPIContexto.Call(^uintptr(1)) // -2: nítido na escala do monitor principal
	}
}

func escala(n int32) int32 {
	d := int32(96)
	if pDPISistema.Find() == nil {
		if r, _, _ := pDPISistema.Call(); r >= 96 {
			d = int32(r)
		}
	}
	return n * d / 96
}

func dadosDoComputador() ([]linhaInfo, bool) {
	nome, _ := os.Hostname()
	l := []linhaInfo{{"Nome do computador", nome}, {"Usuário", os.Getenv("USERNAME")}, {"IP", ipPrincipal()}}
	_, so := sistema()
	so, _, _ = strings.Cut(so, " (") // o número da compilação só interessa ao painel
	l = append(l, linhaInfo{"Windows", so}, linhaInfo{"Memória", tamanhoGB(memoria().total)})
	ds := discos()
	for i, d := range ds {
		if i == 4 {
			l = append(l, linhaInfo{"Outros discos", fmt.Sprint(len(ds) - 4)})
			break
		}
		l = append(l, linhaInfo{"Disco " + d.Nome, tamanhoGB(uint64(float64(d.Total)*(100-d.Uso)/100)) + " livres de " + tamanhoGB(d.Total)})
	}
	id := "Não instalado"
	var e EstadoPublico
	if b, err := os.ReadFile(caminhoEstado()); err == nil && json.Unmarshal(b, &e) == nil && e.Acesso != "" {
		id = separarID(e.Acesso)
	}
	return append(l, linhaInfo{"ID do acesso remoto", id}), e.Acesso != ""
}

// Escolher a rota não envia nada pela rede.
func ipPrincipal() string {
	if c, err := net.Dial("udp4", "8.8.8.8:53"); err == nil {
		defer c.Close()
		if a, ok := c.LocalAddr().(*net.UDPAddr); ok && !a.IP.IsUnspecified() {
			return a.IP.String()
		}
	}
	for _, r := range redes() {
		for _, t := range r.IPs {
			if ip := net.ParseIP(t); ip != nil && ip.To4() != nil {
				return t
			}
		}
	}
	return "Sem rede"
}

// Devolve ponteiro, e não número: assim o texto continua vivo até o Windows terminar de ler.
func utf(s string) *uint16 {
	p, _ := windows.UTF16PtrFromString(strings.ReplaceAll(s, "\x00", ""))
	return p
}

// Reduz pela média: cada ponto novo junta os pontos antigos que ele cobre.
func reduzir(m image.Image, larg, alt int) []byte {
	b := m.Bounds()
	r := make([]byte, larg*alt*4)
	for y := range alt {
		for x := range larg {
			x0, x1 := x*b.Dx()/larg, max((x+1)*b.Dx()/larg, x*b.Dx()/larg+1)
			y0, y1 := y*b.Dy()/alt, max((y+1)*b.Dy()/alt, y*b.Dy()/alt+1)
			var sr, sg, sb, n uint32
			for j := y0; j < y1; j++ {
				for i := x0; i < x1; i++ {
					cr, cg, cb, _ := m.At(b.Min.X+i, b.Min.Y+j).RGBA()
					sr, sg, sb, n = sr+cr>>8, sg+cg>>8, sb+cb>>8, n+1
				}
			}
			p := (y*larg + x) * 4
			r[p], r[p+1], r[p+2], r[p+3] = byte(sb/n), byte(sg/n), byte(sr/n), 255
		}
	}
	return r
}

func imagemLogo(larg int32) (uintptr, int32) {
	m, err := png.Decode(bytes.NewReader(logoInfo))
	if err != nil {
		return 0, 0
	}
	alt := larg * int32(m.Bounds().Dy()) / int32(m.Bounds().Dx())
	cab := struct {
		tam           uint32
		larg, alt     int32
		planos, bits  uint16
		comp, tamImg  uint32
		xppm, yppm    int32
		usadas, impor uint32
	}{tam: 40, larg: larg, alt: -alt, planos: 1, bits: 32}
	var pontos unsafe.Pointer
	h, _, _ := pCriaImagem.Call(0, uintptr(unsafe.Pointer(&cab)), 0, uintptr(unsafe.Pointer(&pontos)), 0, 0)
	if h == 0 || pontos == nil {
		return 0, 0
	}
	copy(unsafe.Slice((*byte)(pontos), int(larg*alt*4)), reduzir(m, int(larg), int(alt)))
	return h, alt
}

func copiarTexto(s string) error {
	if r, _, err := pAbreArea.Call(infoAberta); r == 0 {
		return err
	}
	defer func() { _, _, _ = pFechaArea.Call() }()
	_, _, _ = pLimpaArea.Call()
	t, err := windows.UTF16FromString(s)
	if err != nil {
		return err
	}
	tam := uintptr(len(t) * 2)
	h, _, err := pReserva.Call(0x42, tam)
	if h == 0 {
		return err
	}
	p, _, _ := pPrende.Call(h)
	if p != 0 {
		_, _, _ = pMoveMemoria.Call(p, uintptr(unsafe.Pointer(&t[0])), tam)
		_, _, _ = pSolta.Call(h)
		if r, _, _ := pGravaArea.Call(13, h); r != 0 {
			return nil
		}
	}
	_, _, _ = pLibera.Call(h)
	return errors.New("a área de transferência não aceitou o texto")
}

func cor(r, g, b uintptr) uintptr { return r | g<<8 | b<<16 }

func desenharBotao(d *itemDesenho) {
	fundo, borda, letra := cor(255, 255, 255), cor(150, 160, 172), cor(27, 36, 48)
	if d.id == botaoWhats {
		fundo, letra = cor(11, 110, 62), cor(255, 255, 255)
		borda = fundo
	}
	if d.estado&1 != 0 { // apertado
		if d.id == botaoWhats {
			fundo = cor(8, 84, 47)
		} else {
			fundo = cor(232, 236, 241)
		}
	}
	_, _, _ = pPreenche.Call(d.tela, uintptr(unsafe.Pointer(&d.r)), infoBranco)
	b, _, _ := pPincel.Call(fundo)
	c, _, _ := pCriaPena.Call(0, 1, borda)
	ab, _, _ := pUsaObjeto.Call(d.tela, b)
	ac, _, _ := pUsaObjeto.Call(d.tela, c)
	raio := uintptr(escala(8))
	_, _, _ = pCantoRedondo.Call(d.tela, uintptr(d.r.e), uintptr(d.r.t), uintptr(d.r.d), uintptr(d.r.b), raio, raio)
	_, _, _ = pUsaObjeto.Call(d.tela, ab)
	_, _, _ = pUsaObjeto.Call(d.tela, ac)
	_, _, _ = pApagaObjeto.Call(b)
	_, _, _ = pApagaObjeto.Call(c)
	nome := make([]uint16, 64)
	n, _, _ := pEnviaMsg.Call(d.janela, 0xD, 64, uintptr(unsafe.Pointer(&nome[0])))
	f, _, _ := pEnviaMsg.Call(d.janela, 0x31, 0, 0)
	_, _, _ = pUsaObjeto.Call(d.tela, f)
	_, _, _ = pCorTexto.Call(d.tela, letra)
	_, _, _ = pFundoTexto.Call(d.tela, 1)
	_, _, _ = pDesenhaTexto.Call(d.tela, uintptr(unsafe.Pointer(&nome[0])), n, uintptr(unsafe.Pointer(&d.r)), 1|4|0x20)
	if d.estado&0x10 != 0 && d.estado&0x200 == 0 { // com foco pelo teclado
		r := ret{d.r.e + 4, d.r.t + 4, d.r.d - 4, d.r.b - 4}
		_, _, _ = pFoco.Call(d.tela, uintptr(unsafe.Pointer(&r)))
	}
}

func processarInfo(h uintptr, msg uint32, w uintptr, l unsafe.Pointer) uintptr {
	switch msg {
	case 0x2B: // desenhar botão
		desenharBotao((*itemDesenho)(l))
		return 1
	case 0x138: // cor dos textos
		c := cor(27, 36, 48)
		if infoRotulos[uintptr(l)] {
			c = cor(84, 96, 110)
		}
		_, _, _ = pCorTexto.Call(w, c)
		_, _, _ = pFundoTexto.Call(w, 1)
		return infoBranco
	case 0x111: // botão
		switch w & 0xFFFF {
		case botaoWhats:
			abrir(linkWhatsApp(infoTexto))
		case botaoCopiar:
			t := "Copiado"
			if copiarTexto(infoTexto) != nil {
				t = "Tente de novo"
			}
			_, _, _ = pTextoJanela.Call(uintptr(l), uintptr(unsafe.Pointer(utf(t))))
		case botaoSenha:
			_, _, _ = pTrava.Call(infoGerar, 0)
			_, _, _ = pTextoJanela.Call(infoGerar, uintptr(unsafe.Pointer(utf("Gerando..."))))
			n := infoPedido
			go func() {
				r := pedirSenhaLocal()
				select {
				case <-respostas:
				default:
				}
				respostas <- r
				_, _, _ = pPostMessage.Call(h, msgSenha, uintptr(n), 0)
			}()
		case botaoFechar:
			_, _, _ = pDestroi.Call(h)
		}
		return 0
	case msgSenha:
		if int(w) != infoPedido {
			return 0
		}
		select {
		case r := <-respostas:
			mostrarSenha(h, r)
		default:
		}
		return 0
	case 0x113: // venceu
		_, _, _ = pParaRelogio.Call(h, 7)
		mostrarSenha(h, respostaSenhaLocal{Erro: "Vencida"})
		return 0
	case 0x2: // fechou
		for _, o := range infoObjetos {
			_, _, _ = pApagaObjeto.Call(o)
		}
		infoAberta, infoObjetos, infoRotulos, infoBranco, infoSenha, infoGerar = 0, nil, nil, 0, 0, 0
		infoPedido++
		return 0
	}
	r, _, _ := pDefWindowProc.Call(h, uintptr(msg), w, uintptr(l))
	return r
}

// A senha só aparece aqui. Não entra no "Copiar tudo" nem na mensagem do WhatsApp.
func mostrarSenha(h uintptr, r respostaSenhaLocal) {
	t := r.Erro
	if r.Senha != "" {
		t = r.Senha[:4] + " " + r.Senha[4:] + "   até " + r.Ate.Local().Format("15:04")
		_, _, _ = pSetTimer.Call(h, 7, uintptr(max(time.Until(r.Ate), time.Second).Milliseconds()), 0)
		_, _, _ = pMostra.Call(infoGerar, 0)
	} else {
		_, _, _ = pTextoJanela.Call(infoGerar, uintptr(unsafe.Pointer(utf("Gerar senha"))))
		_, _, _ = pTrava.Call(infoGerar, 1)
		_, _, _ = pMostra.Call(infoGerar, 5)
	}
	l := escala(larguraInfo - 44 - 156)
	x := escala(22 + 156)
	if r.Senha == "" {
		x, l = x+escala(124), l-escala(124)
	}
	_, _, _ = user32.NewProc("MoveWindow").Call(infoSenha, uintptr(x), uintptr(infoYSenha), uintptr(l), uintptr(escala(22)), 1)
	_, _, _ = pTextoJanela.Call(infoSenha, uintptr(unsafe.Pointer(utf(t))))
}

// ehDaInfo faz Tab, Enter e Esc funcionarem na janela.
func ehDaInfo(m *mensagem) bool {
	if infoAberta == 0 {
		return false
	}
	r, _, _ := pDialogo.Call(infoAberta, uintptr(unsafe.Pointer(m)))
	return r != 0
}

func mostrarInfo(linhas []linhaInfo, comSenha bool) error {
	if infoAberta != 0 {
		// Abre de novo para mostrar os dados do momento.
		_, _, _ = pDestroi.Call(infoAberta)
	}
	inst, _, _ := pGetModule.Call(0)
	icn, _, _ := pLoadIcon.Call(inst, 1)
	infoBranco, _, _ = pPincel.Call(cor(255, 255, 255))
	infoObjetos, infoRotulos, infoTexto = []uintptr{infoBranco}, map[uintptr]bool{}, textoInfo(linhas)
	if !infoRegistrada {
		seta, _, _ := pCursor.Call(0, 32512)
		c := classeJanela{proc: windows.NewCallback(processarInfo), instancia: inst, icone: icn, iconePequeno: icn, cursor: seta, fundo: 6}
		c.nome = utf("SJCyberInfo")
		c.tamanho = uint32(unsafe.Sizeof(c))
		if a, _, err := pRegisterClass.Call(uintptr(unsafe.Pointer(&c))); a == 0 {
			return err
		}
		infoRegistrada = true
	}
	fonte := func(tam int32, peso uintptr) uintptr {
		f, _, _ := pFonte.Call(uintptr(-escala(tam)), 0, 0, 0, peso, 0, 0, 0, 1, 0, 0, 5, 0, uintptr(unsafe.Pointer(utf("Segoe UI"))))
		infoObjetos = append(infoObjetos, f)
		return f
	}
	normal, forte := fonte(14, 400), fonte(14, 600)
	logo, altLogo := imagemLogo(escala(220))
	if logo != 0 {
		infoObjetos = append(infoObjetos, logo)
	}
	const linha = 26
	yLinhas := escala(18) + altLogo + escala(44)
	infoYSenha = yLinhas + int32(len(linhas))*escala(linha) + escala(4)
	yBotoes := yLinhas + int32(len(linhas))*escala(linha) + escala(16)
	if comSenha {
		yBotoes += escala(36)
	}
	r := ret{0, 0, escala(larguraInfo), yBotoes + escala(38) + escala(20)}
	const estilo, extra = 0x00C80000, 0x00010000 // título com botão de fechar; navegação por Tab
	_, _, _ = pAjustaJanela.Call(uintptr(unsafe.Pointer(&r)), estilo, 0, extra)
	larg, alt := r.d-r.e, r.b-r.t
	area := ret{0, 0, 1024, 728}
	_, _, _ = pParametros.Call(0x30, 0, uintptr(unsafe.Pointer(&area)), 0)
	x, y := max(area.e, area.d-larg-escala(16)), max(area.t, area.b-alt-escala(16))
	var err error
	infoAberta, _, err = pCreateWindow.Call(extra, uintptr(unsafe.Pointer(utf("SJCyberInfo"))), uintptr(unsafe.Pointer(utf("Informações deste computador"))), estilo, uintptr(x), uintptr(y), uintptr(larg), uintptr(alt), 0, 0, inst, 0)
	if infoAberta == 0 {
		return err
	}
	filho := func(tipo, texto string, est uintptr, x, y, l, a int32, id, f uintptr) uintptr {
		h, _, _ := pCreateWindow.Call(0, uintptr(unsafe.Pointer(utf(tipo))), uintptr(unsafe.Pointer(utf(texto))), 0x50000000|est, uintptr(x), uintptr(y), uintptr(l), uintptr(a), infoAberta, id, inst, 0)
		_, _, _ = pEnviaMsg.Call(h, 0x30, f, 1)
		return h
	}
	m := escala(22)
	if logo != 0 {
		_, _, _ = pEnviaMsg.Call(filho("STATIC", "Informática São José", 0xE, m, escala(18), escala(220), altLogo, 0, normal), 0x172, 0, logo)
	}
	infoRotulos[filho("STATIC", "Suporte: "+telefoneSuporte, 0x80, m, escala(18)+altLogo+escala(8), escala(400), escala(22), 0, normal)] = true
	for i, v := range linhas {
		y := yLinhas + int32(i)*escala(linha)
		infoRotulos[filho("STATIC", v.nome, 0x80, m, y, escala(150), escala(22), 0, normal)] = true
		filho("STATIC", v.valor, 0x80|0x4000, m+escala(156), y, escala(larguraInfo-44-156), escala(22), 0, forte)
	}
	if comSenha {
		infoRotulos[filho("STATIC", "Senha temporária", 0x80, m, infoYSenha, escala(150), escala(22), 0, normal)] = true
		infoSenha = filho("STATIC", "Vale 10 minutos", 0x80, m+escala(156+124), infoYSenha, escala(larguraInfo-44-156-124), escala(22), 0, forte)
		infoGerar = filho("BUTTON", "Gerar senha", 0x1000B, m+escala(156), infoYSenha-escala(5), escala(112), escala(30), botaoSenha, normal)
	}
	whats := filho("BUTTON", "Solicitar suporte via WhatsApp", 0x1000B, m, yBotoes, escala(242), escala(38), botaoWhats, forte)
	filho("BUTTON", "Copiar tudo", 0x1000B, m+escala(250), yBotoes, escala(98), escala(38), botaoCopiar, normal)
	filho("BUTTON", "Fechar", 0x1000B, m+escala(356), yBotoes, escala(80), escala(38), botaoFechar, normal)
	_, _, _ = pMostra.Call(infoAberta, 5)
	_, _, _ = pSetForeground.Call(infoAberta)
	_, _, _ = pDaFoco.Call(whats)
	return nil
}
