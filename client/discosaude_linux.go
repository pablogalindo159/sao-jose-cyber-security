package main

import (
	"context"
	"encoding/json"
	"os/exec"
	"time"
)

// Precisa do pacote smartmontools. Sem ele, a saúde fica como não informada.
func discosFisicos() []DiscoFisico {
	rodar := func(v any, a ...string) bool {
		ctx, fim := context.WithTimeout(context.Background(), 30*time.Second)
		defer fim()
		// O smartctl usa o código de saída para contar problemas do disco: o que vale é o JSON.
		b, _ := exec.CommandContext(ctx, "smartctl", a...).Output()
		return len(b) > 0 && json.Unmarshal(b, v) == nil
	}
	var s struct {
		Devices []struct {
			Name string `json:"name"`
			Type string `json:"type"`
		} `json:"devices"`
	}
	if !rodar(&s, "--scan", "--json") {
		return nil
	}
	l := []DiscoFisico{}
	for _, d := range s.Devices {
		var x smartJSON
		if rodar(&x, "-a", "--json", "-d", d.Type, d.Name) {
			l = append(l, x.disco())
		}
	}
	return arrumarDiscos(l)
}

type smartJSON struct {
	Modelo  string `json:"model_name"`
	Serie   string `json:"serial_number"`
	Rotacao *int   `json:"rotation_rate"`
	Tam     struct {
		Bytes uint64 `json:"bytes"`
	} `json:"user_capacity"`
	Estado *struct {
		Passou bool `json:"passed"`
	} `json:"smart_status"`
	Temp *struct {
		Atual int `json:"current"`
	} `json:"temperature"`
	Ligado *struct {
		Horas int `json:"hours"`
	} `json:"power_on_time"`
	NVMe *struct {
		Uso   int `json:"percentage_used"`
		Erros int `json:"media_errors"`
		Aviso int `json:"critical_warning"`
	} `json:"nvme_smart_health_information_log"`
	ATA struct {
		Tabela []struct {
			ID  int `json:"id"`
			Raw struct {
				Valor int `json:"value"`
			} `json:"raw"`
		} `json:"table"`
	} `json:"ata_smart_attributes"`
}

func (x smartJSON) disco() DiscoFisico {
	d := DiscoFisico{Nome: x.Modelo, Serie: x.Serie, Tamanho: x.Tam.Bytes, Tipo: "SSD"}
	if x.Rotacao != nil && *x.Rotacao > 0 {
		d.Tipo = "HDD"
	}
	if x.Estado != nil {
		d.Situacao = "ok"
		if !x.Estado.Passou {
			d.Situacao = "falha"
		}
	}
	if x.Temp != nil {
		d.Temperatura = &x.Temp.Atual
	}
	if x.Ligado != nil {
		d.Horas = &x.Ligado.Horas
	}
	if x.NVMe != nil {
		d.Desgaste, d.Erros = &x.NVMe.Uso, &x.NVMe.Erros
		if x.NVMe.Aviso != 0 && d.Situacao == "ok" {
			d.Situacao = "atencao"
		}
	}
	for _, a := range x.ATA.Tabela {
		// 197 e 198: setores que o disco não consegue mais ler.
		if a.ID == 197 || a.ID == 198 {
			v := a.Raw.Valor
			if d.Erros == nil || v > *d.Erros {
				d.Erros = &v
			}
		}
	}
	return d
}
