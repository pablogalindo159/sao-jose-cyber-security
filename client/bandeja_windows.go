package main

import (
	"encoding/json"
	"fmt"
	"os"
	"path/filepath"
	"runtime"
	"time"
	"unsafe"

	"golang.org/x/sys/windows"
)

// Ícone ao lado do relógio: mostra se está conectado e como pedir suporte.
// Roda como o usuário, sem acesso à configuração nem ao serviço.

var (
	user32  = windows.NewLazySystemDLL("user32.dll")
	shell32 = windows.NewLazySystemDLL("shell32.dll")

	pRegisterClass  = user32.NewProc("RegisterClassExW")
	pCreateWindow   = user32.NewProc("CreateWindowExW")
	pDefWindowProc  = user32.NewProc("DefWindowProcW")
	pGetMessage     = user32.NewProc("GetMessageW")
	pTranslate      = user32.NewProc("TranslateMessage")
	pDispatch       = user32.NewProc("DispatchMessageW")
	pSetTimer       = user32.NewProc("SetTimer")
	pCreateMenu     = user32.NewProc("CreatePopupMenu")
	pAppendMenu     = user32.NewProc("AppendMenuW")
	pTrackMenu      = user32.NewProc("TrackPopupMenu")
	pDestroyMenu    = user32.NewProc("DestroyMenu")
	pGetCursorPos   = user32.NewProc("GetCursorPos")
	pSetForeground  = user32.NewProc("SetForegroundWindow")
	pPostMessage    = user32.NewProc("PostMessageW")
	pRegisterMsg    = user32.NewProc("RegisterWindowMessageW")
	pLoadIcon       = user32.NewProc("LoadIconW")
	pNotifyIcon     = shell32.NewProc("Shell_NotifyIconW")
	pGetModule      = kernel32.NewProc("GetModuleHandleW")
	msgIcone        = uint32(0x8001)
	msgTarefasNovas uint32
	janela          uintptr
)

type classeJanela struct {
	tamanho, estilo                 uint32
	proc                            uintptr
	extraClasse, extraJanela        int32
	instancia, icone, cursor, fundo uintptr
	menu, nome                      *uint16
	iconePequeno                    uintptr
}

type ponto struct{ x, y int32 }

type mensagem struct {
	janela  uintptr
	msg     uint32
	w, l    uintptr
	tempo   uint32
	p       ponto
	privado uint32
}

type dadosIcone struct {
	tamanho         uint32
	janela          uintptr
	id, flags, msg  uint32
	icone           uintptr
	dica            [128]uint16
	estado, mascara uint32
	info            [256]uint16
	versaoOuTempo   uint32
	titulo          [64]uint16
	infoFlags       uint32
	guid            windows.GUID
	iconeBalao      uintptr
}

func lerEstado() (string, bool) {
	b, err := os.ReadFile(caminhoEstado())
	var e EstadoPublico
	if err != nil || json.Unmarshal(b, &e) != nil || e.Contato.IsZero() {
		return "Aguardando o primeiro contato", false
	}
	if d := time.Since(e.Contato); d > 10*time.Minute {
		return "Sem contato desde " + e.Contato.Local().Format("02/01 15:04"), false
	}
	return "Conectado, último contato às " + e.Contato.Local().Format("15:04"), true
}

func icone(acao uintptr) {
	d := dadosIcone{janela: janela, id: 1, flags: 1 | 2 | 4, msg: msgIcone}
	d.tamanho = uint32(unsafe.Sizeof(d))
	inst, _, _ := pGetModule.Call(0)
	// Recurso 1 é o escudo do programa.
	d.icone, _, _ = pLoadIcon.Call(inst, 1)
	s, _ := lerEstado()
	t, _ := windows.UTF16FromString(nomeProduto + "\n" + s)
	copy(d.dica[:127], t)
	_, _, _ = pNotifyIcon.Call(acao, uintptr(unsafe.Pointer(&d)))
}

func abrir(alvo string) {
	v, _ := windows.UTF16PtrFromString("open")
	a, err := windows.UTF16PtrFromString(alvo)
	if err == nil {
		_ = windows.ShellExecute(0, v, a, nil, nil, windows.SW_SHOWNORMAL)
	}
}

func mostrarMenu() {
	m, _, _ := pCreateMenu.Call()
	item := func(flags, id uintptr, s string) {
		p, _ := windows.UTF16PtrFromString(s)
		_, _, _ = pAppendMenu.Call(m, flags, id, uintptr(unsafe.Pointer(p)))
	}
	s, _ := lerEstado()
	item(3, 0, fmt.Sprintf("%s %s", nomeProduto, versao))
	item(3, 0, s)
	item(0x800, 0, "")
	item(0, 4, "Informações deste computador")
	item(0, 1, "Pedir suporte pelo WhatsApp")
	item(0, 2, "O que é monitorado")
	item(0, 3, "Licenças")
	var p ponto
	_, _, _ = pGetCursorPos.Call(uintptr(unsafe.Pointer(&p)))
	_, _, _ = pSetForeground.Call(janela)
	r, _, _ := pTrackMenu.Call(m, 0x100|0x2, uintptr(p.x), uintptr(p.y), 0, janela, 0)
	_, _, _ = pPostMessage.Call(janela, 0, 0, 0)
	_, _, _ = pDestroyMenu.Call(m)
	e, _ := os.Executable()
	pasta := filepath.Dir(e)
	switch r {
	case 1:
		abrir(linkWhatsApp(""))
	case 2:
		abrir(filepath.Join(pasta, "AVISO.txt"))
	case 3:
		abrir(filepath.Join(pasta, "LICENCAS.txt"))
	case 4:
		if err := mostrarInfo(dadosDoComputador()); err != nil {
			registrar("Janela de informações: %v", err)
		}
	}
}

func processar(h uintptr, msg uint32, w, l uintptr) uintptr {
	switch {
	case msg == msgIcone && (l == 0x202 || l == 0x205):
		mostrarMenu()
		return 0
	case msg == 0x113: // relógio
		icone(1)
		return 0
	case msg == msgTarefasNovas && msgTarefasNovas != 0:
		// O Explorer reiniciou e perdeu os ícones.
		icone(0)
		return 0
	}
	r, _, _ := pDefWindowProc.Call(h, uintptr(msg), w, l)
	return r
}

func bandeja() error {
	runtime.LockOSThread()
	nitidez()
	nm, _ := windows.UTF16PtrFromString(`Local\SJCyberBandeja`)
	if _, err := windows.CreateMutex(nil, false, nm); err == windows.ERROR_ALREADY_EXISTS {
		return nil
	}
	tb, _ := windows.UTF16PtrFromString("TaskbarCreated")
	r, _, _ := pRegisterMsg.Call(uintptr(unsafe.Pointer(tb)))
	msgTarefasNovas = uint32(r)
	inst, _, _ := pGetModule.Call(0)
	nome, _ := windows.UTF16PtrFromString("SJCyberBandeja")
	c := classeJanela{proc: windows.NewCallback(processar), instancia: inst, nome: nome}
	c.tamanho = uint32(unsafe.Sizeof(c))
	if a, _, err := pRegisterClass.Call(uintptr(unsafe.Pointer(&c))); a == 0 {
		return err
	}
	var err error
	janela, _, err = pCreateWindow.Call(0, uintptr(unsafe.Pointer(nome)), uintptr(unsafe.Pointer(nome)), 0, 0, 0, 0, 0, 0, 0, inst, 0)
	if janela == 0 {
		return err
	}
	icone(0)
	_, _, _ = pSetTimer.Call(janela, 1, 60000, 0)
	var m mensagem
	for {
		r, _, _ := pGetMessage.Call(uintptr(unsafe.Pointer(&m)), 0, 0, 0)
		if int32(r) <= 0 {
			icone(2)
			return nil
		}
		if ehDaInfo(&m) {
			continue
		}
		_, _, _ = pTranslate.Call(uintptr(unsafe.Pointer(&m)))
		_, _, _ = pDispatch.Call(uintptr(unsafe.Pointer(&m)))
	}
}
