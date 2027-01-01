package main

import (
	"context"
	"errors"
	"os/exec"
	"strconv"
	"strings"
	"time"
)

// Usa o NUT, se o nobreak USB já estiver configurado nele.
func nobreakUSB() (*Nobreak, error) {
	upsc, err := exec.LookPath("upsc")
	if err != nil {
		return nil, nil
	}
	ctx, fim := context.WithTimeout(context.Background(), 8*time.Second)
	defer fim()
	l, err := exec.CommandContext(ctx, upsc, "-l").Output()
	nomes := strings.Fields(string(l))
	if err != nil || len(nomes) == 0 {
		return nil, err
	}
	b, err := exec.CommandContext(ctx, upsc, nomes[0]).Output()
	if err != nil {
		return nil, err
	}
	return lerNUT(string(b)), nil
}

func comandoShutdown(a ...string) error {
	if b, err := exec.Command("shutdown", a...).CombinedOutput(); err != nil {
		return errors.New(cortar(strings.Join(strings.Fields(string(b)), " ")+" "+err.Error(), 180))
	}
	return nil
}

func desligarEnergia(string) error {
	return comandoShutdown("-h", "+"+strconv.Itoa(segundosEnergia/60), "Faltou energia e a bateria do nobreak está acabando.")
}

func cancelarDesligar() error { return comandoShutdown("-c") }
