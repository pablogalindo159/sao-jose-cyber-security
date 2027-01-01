package main

import "errors"

func instalarWU(string, func(int, int)) ([]ItemWU, bool, error) {
	return nil, false, errors.New("só no Windows")
}

func reiniciarWU(bool) error { return errors.New("só no Windows") }
