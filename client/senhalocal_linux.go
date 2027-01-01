package main

import "context"

func cifrarLocal(b []byte) ([]byte, error)                        { return b, nil }
func decifrarLocal(b []byte) ([]byte, error)                      { return b, nil }
func servirSenhaLocal(context.Context, func() respostaSenhaLocal) {}
