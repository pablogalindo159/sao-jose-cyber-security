package main

import (
	"errors"
	"os/exec"
	"strconv"
	"strings"
	"sync"
	"syscall"
	"unsafe"

	"golang.org/x/sys/windows"
)

var procEnergia = windows.NewLazySystemDLL("kernel32.dll").NewProc("GetSystemPowerStatus")

type energiaWin struct {
	Tomada, Sinais, Pct, Reserva byte
	Segundos, Total              uint32
}

// Notebook também tem bateria, e não é nobreak.
var portatil = sync.OnceValue(func() bool {
	var r struct{ PCSystemType int }
	return powershell(`Get-CimInstance Win32_ComputerSystem | Select-Object PCSystemType | ConvertTo-Json -Compress`, &r) && r.PCSystemType == 2
})

// O Windows mostra como bateria o nobreak que segue o padrão USB (HID).
func nobreakUSB() (*Nobreak, error) {
	var e energiaWin
	if r, _, err := procEnergia.Call(uintptr(unsafe.Pointer(&e))); r == 0 {
		return nil, err
	}
	n := energiaNobreak(e)
	if n == nil || portatil() {
		return nil, nil
	}
	return n, nil
}

func energiaNobreak(e energiaWin) *Nobreak {
	if e.Sinais == 255 || e.Sinais&128 != 0 || e.Tomada > 1 {
		return nil // sem bateria ou sem informação
	}
	n := &Nobreak{Bateria: e.Tomada == 0}
	n.Fraca = n.Bateria && e.Sinais&4 != 0
	if e.Pct <= 100 {
		p := int(e.Pct)
		n.Pct = &p
	}
	if n.Bateria && e.Segundos != 0xFFFFFFFF {
		m := int(e.Segundos / 60)
		n.Minutos = &m
	}
	return n
}

func comandoShutdown(a ...string) error {
	c := exec.Command(sistema32("shutdown.exe"), a...)
	c.SysProcAttr = &syscall.SysProcAttr{HideWindow: true}
	if b, err := c.CombinedOutput(); err != nil {
		return errors.New(cortar(strings.Join(strings.Fields(string(b)), " ")+" "+err.Error(), 180))
	}
	return nil
}

func desligarEnergia(string) error {
	return comandoShutdown("/s", "/f", "/t", strconv.Itoa(segundosEnergia), "/c", "Faltou energia e a bateria do nobreak está acabando. Salve o que estiver aberto: o computador vai desligar em 2 minutos. Se a energia voltar antes, o desligamento é cancelado.")
}

func cancelarDesligar() error { return comandoShutdown("/a") }
