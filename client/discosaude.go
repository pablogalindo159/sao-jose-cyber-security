package main

// Saúde do disco físico (SMART). Situação: ok, atencao ou falha; vazio = o disco não informa.
type DiscoFisico struct {
	Nome        string `json:"nome"`
	Serie       string `json:"serie,omitempty"`
	Tipo        string `json:"tipo,omitempty"`
	Tamanho     uint64 `json:"tamanho"`
	Situacao    string `json:"situacao"`
	Desgaste    *int   `json:"desgaste,omitempty"`    // % da vida útil já usada
	Temperatura *int   `json:"temperatura,omitempty"` // °C
	Horas       *int   `json:"horas,omitempty"`
	Erros       *int   `json:"erros,omitempty"` // leituras que não puderam ser corrigidas
}

func arrumarDiscos(l []DiscoFisico) []DiscoFisico {
	r := []DiscoFisico{}
	for _, d := range l {
		if d.Nome == "" || len(r) >= 32 {
			continue
		}
		d.Nome, d.Serie, d.Tipo = cortar(d.Nome, 150), cortar(d.Serie, 100), cortar(d.Tipo, 20)
		// Leitura sem sentido vale como "não informado".
		limpa := func(p **int, teto int) {
			if *p != nil && (**p < 0 || **p > teto) {
				*p = nil
			}
		}
		limpa(&d.Desgaste, 255)
		if d.Desgaste != nil {
			*d.Desgaste = min(*d.Desgaste, 100)
		}
		limpa(&d.Temperatura, 130)
		if d.Temperatura != nil && *d.Temperatura == 0 {
			d.Temperatura = nil
		}
		limpa(&d.Horas, 1000000)
		limpa(&d.Erros, 2000000000)
		r = append(r, d)
	}
	return r
}
